<?php


namespace SUPT;

use Exception;

/**
 * Data queue. Based on WordPress' options api.
 *
 * @package SUPT
 */
class QueueDao {
	/**
	 * Time to wait to acquire a lock.
	 *
	 * The lock is only held to read and write the queue option (no mail
	 * sending or HTTP inside). Long waits mean the lock holder is starved of
	 * CPU. Must stay well below PHP's max_execution_time.
	 */
	const LOCK_ACQUIRE_TIMEOUT_SECONDS = 15;

	/**
	 * The key under witch the queue is stored
	 *
	 * @var string
	 */
	private $key;

	/**
	 * CronQueue constructor.
	 *
	 * @param string $key the key of the queue
	 */
	public function __construct( $key ) {
		$this->key = FormType::MODEL_NAME . '_' . $key . '_queue';
	}

	/**
	 * Add item to the end of the queue
	 *
	 * @param mixed $item
	 *
	 * @return void
	 * @throws Exception
	 */
	public function push( $item ) {
		$this->_push( $item, true );
	}

	/**
	 * Add item to the end of the queue if not yet in queue
	 *
	 * @param mixed $item
	 *
	 * @return void
	 * @throws Exception
	 */
	public function push_if_not_in_queue( $item ) {
		$this->_push( $item, false );
	}

	/**
	 * Update an existing item in the queue by submission ID and move it to the end of the queue
	 *
	 * @param CrmQueueItem $updated_item The item with updated values
	 * @return bool True if item was found and updated, false otherwise
	 * @throws Exception
	 */
	public function update_and_move_to_end(CrmQueueItem $updated_item) {
		return $this->locked( function () use ( $updated_item ) {
			$queue = $this->get_all();
			$found = false;
			$new_queue = [];

			foreach ($queue as $item) {
				if (!$found && $item instanceof CrmQueueItem &&
					$item->get_submission_id() === $updated_item->get_submission_id()) {
					$found = true; // Skip the old instance
				} else {
					$new_queue[] = $item;
				}
			}

			if ($found) {
				$new_queue[] = $updated_item;
				$this->save($new_queue);
			}

			return $found;
		} );
	}

	/**
	 * Return the first item from the queue and remove it
	 *
	 * @return mixed|null null if queue is empty
	 *
	 * @throws Exception
	 */
	public function pop() {
		return $this->locked( function () {
			$queue = $this->get_all();
			$item  = array_shift( $queue );
			$this->save( $queue );

			return $item;
		} );
	}

	/**
	 * The number of items in the queue
	 *
	 * @return int
	 */
	public function length() {
		return count( $this->get_all() );
	}

	/**
	 * True if there are some items in the queue
	 *
	 * @return bool
	 */
	public function has_items(): bool {
		return 0 < $this->length();
	}

	/**
	 * Get the queue items
	 *
	 * @return array
	 */
	public function get_all() {
		wp_cache_delete( $this->key, 'options' );
		return get_option( $this->key, array() );
	}

	/**
	 * Store the given queue in the database and update the cache
	 *
	 * @param array $queue
	 */
	private function save( $queue ) {
		update_option( $this->key, $queue, false );
	}

	/**
	 * Remove all items from queue
	 */
	public function clear() {
		$this->save( array() );
	}

	/**
	 * Remove item with given index from queue
	 *
	 * @param int $index
	 *
	 * @throws Exception
	 */
	public function remove( int $index ) {
		$this->locked( function () use ( $index ) {
			$queue = $this->get_all();
			unset( $queue[ $index ] );
			$reindexed = array_values( $queue );
			$this->save( $reindexed );
		} );
	}

	/**
	 * Remove elements from queue, that don't satisfy the filter callback.
	 *
	 * @param callable $callback receives a queue item as only argument,
	 *                           must return a boolean. False will remove
	 *                           the item, true will keep it.
	 *
	 * @return int The number of elements removed
	 *
	 * @throws Exception
	 */
	public function filter( callable $callback ): int {
		return $this->locked( function () use ( $callback ) {
			$queue     = $this->get_all();
			$lenBefore = count( $queue );
			$queue     = array_filter( $queue, $callback );
			$lenAfter  = count( $queue );
			$reindexed = array_values( $queue );
			$this->save( $reindexed );

			return $lenBefore - $lenAfter;
		} );
	}

	/**
	 * Run $fn while holding the queue lock. The lock is released even if $fn throws,
	 * so it never stays held until the end of the request.
	 *
	 * @param callable $fn
	 *
	 * @return mixed the return value of $fn
	 * @throws Exception
	 */
	private function locked( callable $fn ) {
		$this->lock();
		try {
			return $fn();
		} finally {
			$this->unlock();
		}
	}

	/**
	 * @throws Exception
	 */
	private function lock() {
		global $wpdb;
		$lock    = $this->get_lock_name();
		$timeout = self::LOCK_ACQUIRE_TIMEOUT_SECONDS;
		$start   = microtime( true );
		$result  = $wpdb->get_var( "SELECT GET_LOCK('$lock', $timeout);" );
		if ( $result !== '1' ) {
			$waited = round( microtime( true ) - $start, 1 );
			throw new Exception(
				"Failed to acquire DB lock \"$lock\": $result (waited {$waited} s)\n"
				. $this->describe_lock_contention( $lock )
			);
		}
	}

	/**
	 * Who holds the lock and who is waiting, for the error report.
	 *
	 * The holder's current query is included with all literals removed,
	 * as it may contain form data. Never throws.
	 *
	 * @param string $lock
	 *
	 * @return string
	 */
	private function describe_lock_contention( $lock ) {
		global $wpdb;

		$lines = array();
		try {
			$uri     = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
			$context = array(
				'sapi=' . PHP_SAPI,
				'cron=' . ( wp_doing_cron() ? 'yes' : 'no' ),
				'ajax=' . ( wp_doing_ajax() ? 'yes' : 'no' ),
				'path=' . substr( $uri, 0, 100 ),
				'pid=' . getmypid(),
				'connection=' . $wpdb->get_var( 'SELECT CONNECTION_ID()' ),
			);
			$lines[] = 'Waiter: ' . implode( ' ', $context );

			$holder = $wpdb->get_var( "SELECT IS_USED_LOCK('$lock')" );
			if ( empty( $holder ) ) {
				$lines[] = 'Holder: none (lock was released meanwhile)';
			} else {
				$row = $wpdb->get_row( $wpdb->prepare(
					'SELECT ID, COMMAND, TIME, STATE, INFO FROM information_schema.PROCESSLIST WHERE ID = %d',
					(int) $holder
				) );
				if ( $row ) {
					$lines[] = sprintf(
						'Holder: connection=%d command=%s time=%ss state=%s query=%s',
						$row->ID,
						$row->COMMAND,
						$row->TIME,
						$row->STATE,
						self::strip_sql( (string) $row->INFO )
					);
				} else {
					$lines[] = "Holder: connection=$holder (not visible in processlist)";
				}
			}

			$waiting = $wpdb->get_var( $wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID != CONNECTION_ID() AND INFO LIKE %s',
				'%GET_LOCK(%' . $wpdb->esc_like( $lock ) . '%'
			) );
			$lines[] = "Other connections waiting: $waiting";
		} catch ( \Throwable $e ) {
			$lines[] = 'Lock diagnostics failed: ' . $e->getMessage();
		}

		return implode( "\n", $lines );
	}

	/**
	 * Remove literals from SQL, so no personal data ends up in error reports.
	 *
	 * @param string $sql
	 *
	 * @return string
	 */
	private static function strip_sql( $sql ) {
		if ( '' === $sql ) {
			return '(idle)';
		}
		$sql = preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/s", "'?'", $sql );
		$sql = preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/s', '"?"', $sql );
		$sql = preg_replace( '/\b\d+\b/', '?', $sql );
		$sql = preg_replace( '/\s+/', ' ', $sql );

		return substr( trim( $sql ), 0, 160 );
	}

	/**
	 * @throws Exception
	 */
	private function unlock() {
		global $wpdb;
		$lock   = $this->get_lock_name();
		$result = $wpdb->get_var( "SELECT RELEASE_LOCK('$lock');" );
		if ( $result !== '1' ) {
			throw new Exception( "Failed to release DB lock \"$lock\": $result" );
		}
	}

	private function get_lock_name(): string {
		global $wpdb;

		return DB_NAME . '.' . $wpdb->postmeta . '.' . $this->key;
	}

	/**
	 * Add item to the end of the queue
	 *
	 * @param mixed $item
	 * @param bool $allow_duplicates prevent adding the same item twice
	 *
	 * @return void
	 * @throws Exception
	 */
	private function _push( $item, $allow_duplicates ) {
		$this->locked( function () use ( $item, $allow_duplicates ) {
			$queue = $this->get_all();
			if ( $allow_duplicates || ! $this->contains( $queue, $item ) ) {
				$queue[] = $item;
				$this->save( $queue );
			}
		} );
	}

	/**
	 * Check if all_items contains item by comparing the values.
	 *
	 * @param $all_items
	 * @param $item
	 *
	 * @return bool
	 */
	private function contains($all_items, $item) {
		if ($item instanceof CrmQueueItem) {
			foreach ($all_items as $queue_item) {
				if ($queue_item instanceof CrmQueueItem &&
					$queue_item->get_submission_id() === $item->get_submission_id()) {
					return true;
				}
			}
			return false;
		}

		// Original comparison for non-CrmQueueItems
		if (is_scalar($item)) {
			return in_array($item, $all_items, true);
		}
		return in_array($item, $all_items, false);
	}
}
