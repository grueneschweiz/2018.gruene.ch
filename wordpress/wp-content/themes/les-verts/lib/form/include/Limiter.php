<?php


namespace SUPT;


class Limiter {
	const OPTION_BASE_KEY = FormType::MODEL_NAME . '-limiter-';

	/**
	 * This must be greater or equal to the greatest submission limit period!
	 *
	 * Period in seconds
	 */
	const LOG_KEEPING_PERIOD = 86400;

	/**
	 * Add always in descending order by period!
	 *
	 * Period in seconds
	 */
	const SUBMISSION_LIMITS_IP = array(
		array( 'attempts' => 300, 'period' => 86400 ),
		array( 'attempts' => 100, 'period' => 3600 ),
		array( 'attempts' => 20, 'period' => 60 ),
		array( 'attempts' => 3, 'period' => 1 ),
	);

	/**
	 * Add always in descending order by period!
	 *
	 * Period in seconds
	 */
	const SUBMISSION_LIMITS_IP_AGENT = array(
		array( 'attempts' => 20, 'period' => 3600 ),
		array( 'attempts' => 5, 'period' => 60 ),
		array( 'attempts' => 1, 'period' => 1 ),
	);

	/**
	 * The submitters ip address
	 *
	 * @var string
	 */
	private $ip;

	/**
	 * The submitters user agent
	 *
	 * @var string
	 */
	private $user_agent;

	/**
	 * Cache the attempts
	 *
	 * @var array (hash => timestamp)
	 */
	private $attempts;

	/**
	 * The wp option_name that holds the submissions
	 *
	 * @var string
	 */
	private $option_key;

	/**
	 * Limiter constructor.
	 */
	public function __construct( string $for ) {
		$this->ip         = $this->get_user_ip();
		$this->user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
		$this->option_key = self::OPTION_BASE_KEY . $for;
	}

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/, checked 2026-11-24).
	 * Filterable with 'supt_form_cloudflare_ip_ranges'.
	 */
	const CLOUDFLARE_IP_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Get visitor IP address.
	 *
	 * Defaults to $_SERVER['REMOTE_ADDR'] to prevent X-Forwarded-For IP spoofing.
	 *
	 * If the request comes from a Cloudflare edge (REMOTE_ADDR in Cloudflare's
	 * ranges), HTTP_CF_CONNECTING_IP holds the visitor's IP and is used. Requests
	 * that bypass Cloudflare can't fake it, as their REMOTE_ADDR isn't Cloudflare's.
	 *
	 * When SUPT_TRUST_PROXY_HEADERS is enabled (e.g. behind another trusted reverse proxy),
	 * checks HTTP_CF_CONNECTING_IP first, then the first valid IP in HTTP_X_FORWARDED_FOR,
	 * regardless of REMOTE_ADDR.
	 *
	 * @return string
	 */
	private function get_user_ip() {
		$trust_proxy = defined( 'SUPT_TRUST_PROXY_HEADERS' ) && \SUPT_TRUST_PROXY_HEADERS;

		if ( ! $trust_proxy && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] )
		     && self::is_cloudflare_ip( $_SERVER['REMOTE_ADDR'] ?? '' ) ) {
			$cf_ip = trim( $_SERVER['HTTP_CF_CONNECTING_IP'] );
			if ( false !== filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
				return $cf_ip;
			}
		}

		if ( $trust_proxy ) {
			if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
				$cf_ip = trim( $_SERVER['HTTP_CF_CONNECTING_IP'] );
				if ( false !== filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
					return $cf_ip;
				}
			}

			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$forwarded_ips = explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] );
				$candidate_ip  = trim( $forwarded_ips[0] );
				if ( false !== filter_var( $candidate_ip, FILTER_VALIDATE_IP ) ) {
					return $candidate_ip;
				}
			}
		}

		$remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
		if ( false !== filter_var( $remote_addr, FILTER_VALIDATE_IP ) ) {
			return $remote_addr;
		}

		return '0.0.0.0';
	}

	/**
	 * True if $ip is in one of Cloudflare's edge ranges.
	 *
	 * @param string $ip
	 *
	 * @return bool
	 */
	private static function is_cloudflare_ip( $ip ) {
		$ip = trim( (string) $ip );
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$ranges = function_exists( 'apply_filters' )
			? (array) apply_filters( 'supt_form_cloudflare_ip_ranges', self::CLOUDFLARE_IP_RANGES )
			: self::CLOUDFLARE_IP_RANGES;

		foreach ( $ranges as $range ) {
			if ( self::ip_in_range( $ip, (string) $range ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * CIDR match for IPv4 and IPv6.
	 *
	 * @param string $ip valid IP address
	 * @param string $cidr e.g. 162.158.0.0/15 or 2606:4700::/32
	 *
	 * @return bool
	 */
	private static function ip_in_range( $ip, $cidr ) {
		if ( false === strpos( $cidr, '/' ) ) {
			return false;
		}
		list( $subnet, $bits ) = explode( '/', $cidr, 2 );

		$ip_bin     = @inet_pton( $ip );
		$subnet_bin = @inet_pton( $subnet );
		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false; // invalid, or IPv4 vs IPv6
		}

		$bits      = (int) $bits;
		$max_bits  = strlen( $ip_bin ) * 8;
		if ( $bits < 0 || $bits > $max_bits ) {
			return false;
		}

		$full_bytes = intdiv( $bits, 8 );
		if ( substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
			return false;
		}

		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}

		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;

		return ( ord( $ip_bin[ $full_bytes ] ) & $mask ) === ( ord( $subnet_bin[ $full_bytes ] ) & $mask );
	}

	/**
	 * Log the attempt and do some housekeeping.
	 *
	 * Log the hashed ip as well as the hashed ip concatenated with the user agent.
	 * Remove old log entries.
	 */
	public function log_attempt() {
		$ip    = $this->hash( $this->ip );
		$ip_ua = $this->hash( $this->ip . $this->user_agent );

		$this->add( $ip );
		$this->add( $ip_ua );
		$this->remove_old();
		$this->save();
	}

	private function hash( $data ) {
		return wp_hash( $data );
	}

	private function add( $hash ) {
		$attempts = $this->get_attempts();

		if ( array_key_exists( $hash, $attempts ) ) {
			$this->attempts[ $hash ][] = time();
		} else {
			$this->attempts[ $hash ] = array( time() );
		}
	}

	private function get_attempts() {
		if ( empty( $this->attempts ) ) {
			$this->attempts = get_option( $this->option_key, array() );
		}

		return $this->attempts;
	}

	/**
	 * Remove old attempts from log.
	 *
	 * Deletes hash entries, where no new entry during the keeping period was made.
	 * This method ensures the log doesn't explode.
	 */
	private function remove_old() {
		if ( empty( $this->get_attempts() ) ) {
			return;
		}

		$keep_limit = time() - self::LOG_KEEPING_PERIOD;

		foreach ( $this->get_attempts() as $hash => $timestamps ) {
			// the newest is to old -> trash all
			if ( end( $timestamps ) < $keep_limit ) {
				unset( $this->attempts[ $hash ] );
			}
		}
	}

	private function save() {
		update_option( $this->option_key, $this->get_attempts(), false );
	}

	/**
	 * Check if the current request hasn't exceeded the limit.
	 *
	 * First check, if the ip is below the limit, then test for the ip & user
	 * agent combination. If either one exceeds the limit, the method returns
	 * false.
	 *
	 * @return bool true if below limit
	 */
	public function below_limit() {
		$ip = $this->hash( $this->ip );

		if ( $this->hash_below_limit( $ip, self::SUBMISSION_LIMITS_IP ) ) {
			$ip_ua = $this->hash( $this->ip . $this->user_agent );

			return $this->hash_below_limit( $ip_ua, self::SUBMISSION_LIMITS_IP_AGENT );
		}

		return false;
	}

	private function hash_below_limit( $hash, $limits ) {
		$all_attempts = $this->get_attempts();

		if ( ! array_key_exists( $hash, $all_attempts ) ) {
			return true;
		}

		$attempts = $all_attempts[ $hash ];

		foreach ( $limits as $limit ) {
			$allowed = $limit['attempts'];
			$period  = $limit['period'];

			$attempts = array_filter( $attempts, function ( $timestamp ) use ( $period ) {
				return $timestamp > ( time() - $period );
			} );

			if ( count( $attempts ) > $allowed ) {
				return false;
			}
		}

		return true;
	}
}
