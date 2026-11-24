<?php


namespace SUPT;


use Exception;
use WP_Error;

class Util {
	/**
	 * Notify the site admin about the error from a static context
	 *
	 * @param string $action
	 * @param mixed $data
	 * @param Exception $exception
	 * @param FormModel|null $form
	 */
	public static function report_form_error( string $action, $data, Exception $exception, $form ) {
		$domain = Util::get_domain();

		if ( is_string( $data ) ) {
			$data_str = $data;
		} else {
			$data_str = print_r( $data, true );
		}

		$error_msg = $exception->__toString();

		$form_name = $form ? $form->get_title() : 'DELETED FORM';
		$form_link = $form ? $form->get_link() : 'DELETED FORM';

		$subject = sprintf(
			__( 'ERROR on form submission: %s - %s', THEME_DOMAIN ),
			$form_name,
			$domain
		);
		$message = sprintf(
			__(
				"Hi Admin of %s\n\n" .
				"There was a problem submitting the form: %s\n" .
				"The following action failed: %s\n\n" .
				"The link to the form: %s\n\n" .
				"The data:\n%s\n\n" .
				"The error:\n%s",
				THEME_DOMAIN
			),
			$domain,
			$form_name,
			$action,
			$form_link,
			$data_str,
			$error_msg
		);

		self::send_mail_to_admin( $subject, $message );
	}

	/**
	 * Return domain of current blog
	 */
	public static function get_domain() {
		$url = get_site_url();
		preg_match( "/^https?:\/\/(www.)?([^\/?:]*)/", $url, $matches );
		if ( $matches && is_array( $matches ) ) {
			return $matches[ count( $matches ) - 1 ];
		}

		return new WP_Error( 'cant-get-domain', 'The domain could not be parsed from the site url', $url );
	}

	/**
	 * Send mail to blog admin
	 *
	 * @param string $subject
	 * @param string $body
	 */
	public static function send_mail_to_admin( $subject, $body ) {
		$to = get_bloginfo( 'admin_email' );
		wp_mail( $to, $subject, $body );
	}

	/**
	 * Add new cron job, if not yet scheduled. Else reschedule.
	 * Notify site admin by email, if scheduling failed.
	 *
	 * Does nothing if a recurring event with the same recurrence is already
	 * due at or before $start. Rescheduling rewrites the autoloaded cron
	 * option twice, which hurts under load (e.g. on every form submission).
	 *
	 * @param string $hook Action hook to execute when event is run.
	 * @param int $start Unix timestamp (UTC) for when to run the event first.
	 * @param string $recurrence How often the event should recur.
	 */
	public static function add_cron( $hook, $start, $recurrence ) {
		$next = self::next_recurring_run( $hook, $recurrence );
		if ( null !== $next && $next <= $start ) {
			return;
		}

		self::remove_cron( $hook );

		$scheduled = wp_schedule_event(
			$start,
			$recurrence,
			$hook,
			[ wp_generate_uuid4() ] // pass unique value to bypass the 10 minutes scheduling pause
		);

		if ( ! $scheduled ) {
			$domain  = self::get_domain();
			$subject = sprintf(
				__( 'ERROR scheduling wp_cron: %s', THEME_DOMAIN ),
				$domain
			);
			$message = sprintf(
				__(
					"Hi Admin\n\n" .
					"The wp_cron job %s could not be scheduled on %s.\n" .
					"Fix this soon, else the form submission won't work as expected.\n" .
					"There is no further info about the error, as WordPress only returns 'false' :(",
					THEME_DOMAIN
				),
				$hook,
				$domain
			);
			self::send_mail_to_admin(
				$subject,
				$message
			);
		}
	}

	/**
	 * Timestamp of the next run of a recurring event of $hook with the given
	 * recurrence. Looks at all args, as add_cron() adds a random one (so
	 * wp_next_scheduled() can't find it).
	 *
	 * @param string $hook
	 * @param string $recurrence
	 *
	 * @return int|null null if not scheduled
	 */
	private static function next_recurring_run( $hook, $recurrence ) {
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( empty( $hooks[ $hook ] ) ) {
				continue;
			}
			foreach ( $hooks[ $hook ] as $event ) {
				if ( isset( $event['schedule'] ) && $recurrence === $event['schedule'] ) {
					return (int) $timestamp; // cron array is sorted by timestamp
				}
			}
		}

		return null;
	}

	/**
	 * Remove cron job
	 *
	 * @param string $hook
	 */
	public static function remove_cron( $hook ) {
		wp_unschedule_hook( $hook );
	}

	/**
	 * Unschedule any cron jobs from the mailer and the crm saver
	 */
	public static function remove_all_crons() {
		require_once 'Mailer.php';
		require_once 'SyncProcessor.php';

		self::remove_cron( Mailer::CRON_HOOK_MAIL_SEND );
		self::remove_cron( SyncProcessor::CRON_HOOK_CRM_MC_SAVE );
	}

	/**
	 * Return the group id for possible duplicates, defined in the form settings
	 *
	 * @return int|false false if not defined
	 */
	public static function get_setting_duplicate_group_id() {
		$group_id = get_field( 'group_id_duplicates', 'option' );

		return empty( $group_id ) ? false : (int) $group_id;
	}

	/**
	 * Return the group id for new records, defined in the form settings
	 *
	 * @return int
	 */
	public static function get_setting_default_group_id() {
		return (int) get_field( 'group_id', 'option' );
	}

	/**
	 * Determine whether strict headless-bot anti-spam protection is enabled.
	 *
	 * Enabled by default across all instances/sites. Can be disabled globally via
	 * the SUPT_FORM_STRICT_ANTISPAM constant in wp-config.php or per site via the
	 * 'form_strict_antispam_disabled' ACF option in Forms -> Settings.
	 *
	 * @return bool
	 */
	public static function is_strict_antispam_enabled(): bool {
		if ( defined( 'SUPT_FORM_STRICT_ANTISPAM' ) ) {
			return (bool) \SUPT_FORM_STRICT_ANTISPAM;
		}

		if ( function_exists( 'get_field' ) && get_field( 'form_strict_antispam_disabled', 'option' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Return the required number of leading hex zeros for Proof-of-Work verification.
	 *
	 * @return int
	 */
	public static function get_pow_difficulty(): int {
		if ( ! self::is_strict_antispam_enabled() ) {
			return 0;
		}

		if ( defined( 'SUPT_FORM_POW_DIFFICULTY' ) ) {
			return max( 0, min( 6, (int) \SUPT_FORM_POW_DIFFICULTY ) );
		}

		return 3;
	}


    /**
     * Log that the item was processed
     *
     * @param CrmQueueItem $item The item that was processed
     * @param string $system The system that processed the item
     */
    public static function logProcessed(CrmQueueItem $item, string $system): void {
        self::debug_log("submissionId={$item->get_submission_id()} msg=Processed by $system");
    }

	public static function debug_log( string $message ) {
		if ( defined( 'LES_VERTS_FORM_DEBUG_LOG' ) && LES_VERTS_FORM_DEBUG_LOG ) {
			$timestamp = date_create()->format( DATE_RFC3339_EXTENDED );
			/** @noinspection ForgottenDebugOutputInspection */
			error_log( "$timestamp   $message\n", 3, ABSPATH . '/form.log' );
		}
	}
}
