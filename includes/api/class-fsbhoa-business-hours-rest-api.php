<?php
/**
 * Business hours API: when is the building open, day by day?
 *
 *   GET /wp-json/fsbhoa/v1/business-hours?from=YYYY-MM-DD&days=7      (header X-API-KEY: Access Verification API Key)
 *   -> { "door": "Back Door", "timezone": "America/Los_Angeles",
 *        "days": [ { "date": "2026-12-31", "weekday": "thu", "schedule": "New Years",
 *                    "periods": [ { "open": "08:00", "close": "19:00" } ] }, ... ] }
 *
 * Rule (HOA): the "business hours door" (General Settings, e.g. the Lodge Back Door) is unlocked exactly
 * while the building is open. So the open periods are read from that door's automated tasks:
 * "Unlock (Normally Open)" opens, "Unlock by Card (Controlled)" or "Locked" closes. Each date uses the
 * schedule the nightly sync would load on it (a holiday whose dates cover it, otherwise the default).
 * A period that runs past midnight ends at "24:00" and the next day starts at "00:00".
 * Read-only. Used by the lighting plugin ("Follow Business Hours"); kept free of any lighting code.
 * Same file in V1 (fsbhoa_ac v1-production) and V2 (fsbhoa_ac_core). Claude for dkeen, 2026-12-28.
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Fsbhoa_Business_Hours_REST_API {

    const DOOR_OPTION = 'fsbhoa_ac_business_hours_door';
    const MAX_DAYS    = 31;

    public function register_routes() {
        register_rest_route( 'fsbhoa/v1', '/business-hours', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'get_business_hours' ),
            // The key check of the verification API: static in V2, an instance method in V1 (kiosk key); an instance works for both.
            'permission_callback' => array( new Fsbhoa_Verification_REST_API(), 'api_key_permission_check' ),
            'args'                => array(
                'from' => array( 'required' => false, 'validate_callback' => function ( $v ) { return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ); } ),
                'days' => array( 'required' => false, 'validate_callback' => function ( $v ) { return is_numeric( $v ) && $v >= 1 && $v <= self::MAX_DAYS; } ),
            ),
        ) );
    }

    public function get_business_hours( WP_REST_Request $request ) {
        global $wpdb;
        $door_id = (int) get_option( self::DOOR_OPTION, 0 );
        if ( ! $door_id ) {
            return new WP_Error( 'not_configured', 'No business hours door is set (General Settings > Operational Settings).', array( 'status' => 503 ) );
        }
        $door = $wpdb->get_row( $wpdb->prepare( 'SELECT door_record_id, controller_record_id, door_number_on_controller, friendly_name FROM ac_doors WHERE door_record_id = %d', $door_id ) );
        if ( $wpdb->last_error ) {
            return new WP_Error( 'db_error', 'Database error reading the door.', array( 'status' => 500 ) );
        }
        if ( ! $door ) {
            return new WP_Error( 'not_configured', 'The business hours door no longer exists.', array( 'status' => 503 ) );
        }

        $tz    = wp_timezone();
        $from  = $request->get_param( 'from' ) ?: ( new DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' );
        $count = (int) ( $request->get_param( 'days' ) ?: 7 );
        $day   = new DateTimeImmutable( $from, $tz );

        $days = array();
        try {
            $open = $this->day_periods( $door, $day->modify( '-1 day' ), false )['open_at_end'];  // how the night before ended
            for ( $i = 0; $i < $count; $i++, $day = $day->modify( '+1 day' ) ) {
                $r      = $this->day_periods( $door, $day, $open );
                $open   = $r['open_at_end'];
                $days[] = array(
                    'date'     => $day->format( 'Y-m-d' ),
                    'weekday'  => strtolower( $day->format( 'D' ) ),
                    'schedule' => $r['schedule'],
                    'periods'  => $r['periods'],
                );
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'db_error', $e->getMessage(), array( 'status' => 500 ) );
        }

        $response = new WP_REST_Response( array(
            'door'     => $door->friendly_name,
            'timezone' => wp_timezone_string(),
            'days'     => $days,
        ), 200 );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }

    /**
     * Open periods of one date. $open_at_start: the door was still unlocked at midnight.
     * Returns [ 'schedule' => name, 'periods' => [ [open, close], ... ], 'open_at_end' => bool ].
     */
    private function day_periods( $door, DateTimeImmutable $day, $open_at_start ) {
        global $wpdb;
        $date = $day->format( 'Y-m-d' );

        // The schedule the nightly sync loads on this date (same rule as fsbhoa_get_active_schedule_id()).
        $schedule = $wpdb->get_row( $wpdb->prepare(
            'SELECT schedule_id, name FROM ac_schedules WHERE is_default = 0 AND start_date <= %s AND end_date >= %s ORDER BY start_date DESC LIMIT 1',
            $date, $date
        ) );
        if ( ! $schedule ) {
            $schedule = $wpdb->get_row( 'SELECT schedule_id, name FROM ac_schedules WHERE is_default = 1 ORDER BY schedule_id LIMIT 1' );
        }
        if ( $wpdb->last_error ) {
            throw new Exception( 'Database error reading schedules.' );
        }
        if ( ! $schedule ) {
            return array( 'schedule' => null, 'periods' => array(), 'open_at_end' => false );
        }

        $col   = 'on_' . strtolower( $day->format( 'D' ) );   // on_mon .. on_sun
        $tasks = $wpdb->get_results( $wpdb->prepare(
            "SELECT task_type, start_time FROM ac_task_list
              WHERE schedule_id = %d AND enabled = 1 AND {$col} = 1
                AND ( controller_id IS NULL OR controller_id = %d )
                AND ( door_number IS NULL OR door_number = %d )
              ORDER BY start_time, id",
            $schedule->schedule_id, $door->controller_record_id, $door->door_number_on_controller
        ) );
        if ( $wpdb->last_error ) {
            throw new Exception( 'Database error reading door tasks.' );
        }

        $periods = array();
        $since   = $open_at_start ? '00:00' : null;
        foreach ( $tasks as $t ) {
            $at = substr( $t->start_time, 0, 5 );
            if ( (int) $t->task_type === 2 ) {                 // Unlock (Normally Open)
                if ( $since === null ) $since = $at;
            } elseif ( $since !== null ) {                     // Controlled or Locked
                if ( $at > $since ) $periods[] = array( 'open' => $since, 'close' => $at );
                $since = null;
            }
        }
        if ( $since !== null ) {
            $periods[] = array( 'open' => $since, 'close' => '24:00' );
        }
        return array( 'schedule' => $schedule->name, 'periods' => $periods, 'open_at_end' => $since !== null );
    }

    /** General Settings field: which door is unlocked exactly while the building is open. */
    public static function register_setting_field() {
        register_setting( 'fsbhoa_general_options', self::DOOR_OPTION, 'absint' );
        add_settings_field(
            self::DOOR_OPTION . '_field',
            'Business Hours Door',
            array( __CLASS__, 'render_door_field' ),
            'fsbhoa_ac_main_menu',
            'fsbhoa_ac_operational_section'
        );
    }

    public static function render_door_field() {
        global $wpdb;
        $current = (int) get_option( self::DOOR_OPTION, 0 );
        $doors   = $wpdb->get_results( 'SELECT door_record_id, friendly_name FROM ac_doors ORDER BY friendly_name' );
        echo '<select name="' . esc_attr( self::DOOR_OPTION ) . '"><option value="0">(not set)</option>';
        foreach ( (array) $doors as $d ) {
            echo '<option value="' . (int) $d->door_record_id . '" ' . selected( $current, (int) $d->door_record_id, false ) . '>' . esc_html( $d->friendly_name ) . '</option>';
        }
        echo '</select><p class="description">The door that is unlocked exactly while the building is open (its automated tasks). '
            . 'Other systems read the opening hours from it through /wp-json/fsbhoa/v1/business-hours, e.g. the lighting system\'s "Follow Business Hours".</p>';
    }
}

add_action( 'admin_init', array( 'Fsbhoa_Business_Hours_REST_API', 'register_setting_field' ), 20 );
