<?php
/**
 * Guardlens Brain: JSON-based Local AI Engine
 *
 * Learns site behavior patterns, predicts failures, and auto-heals issues.
 * Uses flat-file JSON storage with file locking for safe concurrent access.
 *
 * @package Guardlens
 */

/**
 * Class Guardlens_Brain
 *
 * Core AI engine for pattern learning and prediction.
 *
 * @package Guardlens
 */
class Guardlens_Brain {

	/**
	 * Brain data file path.
	 *
	 * @var string
	 */
	private $brain_file;

	/**
	 * Action log file path.
	 *
	 * @var string
	 */
	private $log_file;

	/**
	 * Maximum log entries before pruning.
	 *
	 * @var int
	 */
	private $max_logs = 1000;

	/**
	 * How many cron observations to keep for rolling averages.
	 *
	 * @var int
	 */
	private $max_observations = 48; // ~12 hours at 15-min intervals.

	/**
	 * Default thresholds for deviation detection.
	 *
	 * @var array
	 */
	private $default_thresholds = array(
		'load_time'      => 0.40,
		'error_rate'     => 3,
		'disk_usage'     => 0.85,
		'memory_usage'   => 0.85,
		'db_size_change' => 0.20,
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->brain_file = GUARDLENS_BRAIN_DIR . 'brain.json';
		$this->log_file   = GUARDLENS_BRAIN_DIR . 'action-log.json';
	}

	/**
	 * Initialize baseline data on first activation.
	 */
	public function init_baseline() {
		$load_time = $this->measure_load_time();
		$errors    = $this->count_recent_errors();

		$baseline = array(
			'created'          => time(),
			'updated'          => time(),
			'load_time_avg'    => $load_time,
			'load_time_peak'   => $load_time,
			'load_time_min'    => $load_time,
			'error_count_24h'  => $errors,
			'error_rate_avg'   => $errors,
			'db_size'          => $this->get_db_size(),
			'disk_usage'       => $this->get_disk_usage(),
			'memory_usage'     => $this->get_memory_usage(),
			'active_plugins'   => $this->hash_plugins(),
			'cron_count'       => count( _get_cron_array() ),
			'peak_hours'       => $this->detect_peak_hours(),
			'total_requests'   => 1,
		);

		$brain = array(
			'version'           => GUARDLENS_VERSION,
			'baseline'          => $baseline,
			'observations'      => array(), // Rolling window of metric snapshots.
			'predictions'       => array(),
			'action_history'    => array(),
			'confidence_scores' => array(),
			'patterns'          => array(),
			'status'            => 'learning',
			'status_message'    => __( 'Learning your site patterns. Check back in 24 hours.', 'sentinel' ),
			'accuracy'          => 0,
			'ghost_mode'        => false,
		);

		$this->write_json( $this->brain_file, $brain );
		$this->write_json( $this->log_file, array() );
	}

	/**
	 * Collect current site metrics.
	 *
	 * @return array Current metrics.
	 */
	public function collect_metrics() {
		return array(
			'timestamp'       => time(),
			'load_time'       => $this->measure_load_time(),
			'error_count_24h' => $this->count_recent_errors(),
			'db_size'         => $this->get_db_size(),
			'disk_usage'      => $this->get_disk_usage(),
			'memory_usage'    => $this->get_memory_usage(),
			'active_plugins'  => $this->hash_plugins(),
			'cron_count'      => count( _get_cron_array() ),
		);
	}

	/**
	 * Record a metric observation and update the rolling baseline.
	 *
	 * Called every cron cycle. Keeps a sliding window of recent observations
	 * and recalculates averages, peaks, and patterns from real data.
	 *
	 * @param array $metrics Metrics from collect_metrics().
	 */
	public function record_observation( $metrics ) {
		$brain = $this->get_brain_data();

		// Append the new observation to the rolling window.
		$observations   = $brain['observations'] ?? array();
		$observations[] = $metrics;

		// Keep only the most recent N observations.
		if ( count( $observations ) > $this->max_observations ) {
			$observations = array_slice( $observations, -$this->max_observations );
		}

		$brain['observations']    = $observations;
		$brain['baseline']        = $this->recalculate_baseline( $brain['baseline'], $observations, $metrics );
		$brain['patterns']        = $this->detect_patterns( $observations, $brain['patterns'] ?? array() );
		$brain['baseline']['total_requests'] = count( $observations );

		// Move to 'predicting' status once we have enough observations (24h worth).
		$obs_count = count( $observations );
		if ( 'learning' === $brain['status'] && $obs_count >= 96 ) { // 96 = 24h at 15min.
			$brain['status']         = 'predicting';
			$brain['status_message'] = __( 'Brain is predicting and ready to auto-heal.', 'sentinel' );
		} elseif ( 'learning' === $brain['status'] ) {
			$hours_remaining = ceil( ( 96 - $obs_count ) * 15 / 60 );
			$brain['status_message'] = sprintf(
				/* translators: %d: hours remaining */
				__( 'Learning your site patterns. ~%d hours remaining.', 'sentinel' ),
				$hours_remaining
			);
		}

		$this->write_json( $this->brain_file, $brain );
	}

	/**
	 * Recalculate baseline averages, peaks, and error rate from observations.
	 *
	 * Uses exponential moving average (EMA) to weight recent data more heavily,
	 * so a one-off slow request doesn't permanently skew the baseline.
	 *
	 * @param array $baseline     Current baseline.
	 * @param array $observations Full rolling window.
	 * @param array $latest       The newest metric snapshot.
	 * @return array Updated baseline.
	 */
	private function recalculate_baseline( $baseline, $observations, $latest ) {
		$count = count( $observations );
		if ( $count === 0 ) {
			return $baseline;
		}

		// EMA smoothing factor — higher = more weight on recent observations.
		$alpha = 2 / ( min( $count, 20 ) + 1 );

		// Load time: EMA + track true peak and min across the window.
		$load_times              = array_column( $observations, 'load_time' );
		$baseline['load_time_avg']  = $this->ema( $load_times, $alpha );
		$baseline['load_time_peak'] = max( $load_times );
		$baseline['load_time_min']  = min( $load_times );

		// Error rate: rolling average of 24h error counts.
		$error_counts             = array_column( $observations, 'error_count_24h' );
		$baseline['error_rate_avg'] = round( array_sum( $error_counts ) / $count, 2 );
		$baseline['error_count_24h'] = $latest['error_count_24h'];

		// Memory: EMA.
		$mem_usages              = array_column( $observations, 'memory_usage' );
		$baseline['memory_usage'] = $this->ema( $mem_usages, $alpha );

		// Disk: use the latest value (disk usage only goes up, don't smooth it).
		$baseline['disk_usage'] = $latest['disk_usage'];

		// DB size: EMA.
		$db_sizes            = array_column( $observations, 'db_size' );
		$baseline['db_size'] = (int) $this->ema( $db_sizes, $alpha );

		// Plugin hash and cron count: always latest.
		$baseline['active_plugins'] = $latest['active_plugins'];
		$baseline['cron_count']     = $latest['cron_count'];

		// Refresh peak hours periodically (every 24 observations ≈ 6h).
		if ( count( $observations ) % 24 === 0 ) {
			$baseline['peak_hours'] = $this->detect_peak_hours();
		}

		$baseline['updated'] = time();

		return $baseline;
	}

	/**
	 * Calculate Exponential Moving Average for a series of values.
	 *
	 * @param array $values Series of numeric values (oldest first).
	 * @param float $alpha  Smoothing factor (0 < alpha <= 1).
	 * @return float EMA value rounded to 4 decimal places.
	 */
	private function ema( $values, $alpha ) {
		if ( empty( $values ) ) {
			return 0;
		}
		$ema = $values[0];
		for ( $i = 1, $n = count( $values ); $i < $n; $i++ ) {
			$ema = $alpha * $values[ $i ] + ( 1 - $alpha ) * $ema;
		}
		return round( $ema, 4 );
	}

	/**
	 * Detect recurring patterns from the observation window.
	 *
	 * Looks for metrics that have exceeded thresholds multiple times. A pattern
	 * is marked as 'recurring' once it has been seen 3+ times, which unlocks the
	 * confidence boost in calculate_confidence().
	 *
	 * @param array $observations Rolling window of metrics.
	 * @param array $patterns     Existing pattern data.
	 * @return array Updated patterns.
	 */
	private function detect_patterns( $observations, $patterns ) {
		$thresholds   = $this->default_thresholds;
		$breach_count = array(
			'load_time'    => 0,
			'error_rate'   => 0,
			'disk_usage'   => 0,
			'memory_usage' => 0,
			'db_size'      => 0,
		);

		// Count how many observations show each metric above threshold.
		foreach ( $observations as $obs ) {
			if ( isset( $obs['load_time'] ) ) {
				$avg = array_sum( array_column( $observations, 'load_time' ) ) / count( $observations );
				if ( $avg > 0 && ( $obs['load_time'] - $avg ) / $avg > $thresholds['load_time'] ) {
					$breach_count['load_time']++;
				}
			}
			if ( isset( $obs['error_count_24h'] ) && $obs['error_count_24h'] > $thresholds['error_rate'] ) {
				$breach_count['error_rate']++;
			}
			if ( isset( $obs['disk_usage'] ) && $obs['disk_usage'] > $thresholds['disk_usage'] ) {
				$breach_count['disk_usage']++;
			}
			if ( isset( $obs['memory_usage'] ) && $obs['memory_usage'] > $thresholds['memory_usage'] ) {
				$breach_count['memory_usage']++;
			}
		}

		// Build pattern list — mark as recurring if breach seen 3+ times.
		$updated_patterns = array();
		foreach ( $breach_count as $type => $count ) {
			if ( $count > 0 ) {
				$updated_patterns[] = array(
					'type'      => $type,
					'count'     => $count,
					'recurring' => $count >= 3,
					'last_seen' => time(),
				);
			}
		}

		return $updated_patterns;
	}

	/**
	 * Analyze deviation from the learned baseline.
	 *
	 * @param array $metrics Current metrics.
	 * @return array Deviation report.
	 */
	public function analyze_deviation( $metrics ) {
		$brain    = $this->get_brain_data();
		$baseline = $brain['baseline'];
		$result   = array( 'exceeded' => false, 'type' => '', 'severity' => 0, 'details' => array() );

		if ( empty( $baseline ) ) {
			return $result;
		}

		$thresholds = $this->get_thresholds( $brain );

		// Load time: compare against EMA average, not the one-time baseline snapshot.
		if ( $baseline['load_time_avg'] > 0 ) {
			$load_dev = ( $metrics['load_time'] - $baseline['load_time_avg'] ) / $baseline['load_time_avg'];
			if ( $load_dev > $thresholds['load_time'] ) {
				$result['details'][] = array( 'metric' => 'load_time', 'deviation' => round( $load_dev * 100, 1 ) );
				$result['severity']  = max( $result['severity'], $load_dev );
			}
		}

		// Error rate: compare against rolling average, not a fixed baseline value.
		$error_baseline = $baseline['error_rate_avg'] ?? $baseline['error_count_24h'];
		$error_dev      = $metrics['error_count_24h'] - $error_baseline;
		if ( $error_dev > $thresholds['error_rate'] ) {
			$result['details'][] = array( 'metric' => 'error_rate', 'deviation' => $error_dev );
			$result['severity']  = max( $result['severity'], $error_dev / 10 );
		}

		if ( $baseline['db_size'] > 0 ) {
			$db_dev = abs( $metrics['db_size'] - $baseline['db_size'] ) / $baseline['db_size'];
			if ( $db_dev > $thresholds['db_size_change'] ) {
				$result['details'][] = array( 'metric' => 'db_size', 'deviation' => round( $db_dev * 100, 1 ) );
				$result['severity']  = max( $result['severity'], $db_dev );
			}
		}

		if ( $metrics['disk_usage'] > $thresholds['disk_usage'] ) {
			$result['details'][] = array( 'metric' => 'disk_usage', 'deviation' => round( $metrics['disk_usage'] * 100, 1 ) );
			$result['severity']  = max( $result['severity'], $metrics['disk_usage'] );
		}

		if ( $metrics['memory_usage'] > $thresholds['memory_usage'] ) {
			$result['details'][] = array( 'metric' => 'memory_usage', 'deviation' => round( $metrics['memory_usage'] * 100, 1 ) );
			$result['severity']  = max( $result['severity'], $metrics['memory_usage'] );
		}

		if ( ! empty( $result['details'] ) ) {
			$result['exceeded'] = true;
			$result['type']     = $result['details'][0]['metric'];
		}

		return $result;
	}

	/**
	 * Calculate prediction confidence from deviation + history + patterns.
	 *
	 * @param array $deviation Deviation data.
	 * @return float Confidence percentage.
	 */
	public function calculate_confidence( $deviation ) {
		$brain  = $this->get_brain_data();
		$base   = min( 50 + ( $deviation['severity'] * 30 ), 90 );
		$adjust = 0;

		// Boost confidence if we've successfully healed this type of issue before.
		if ( ! empty( $brain['action_history'] ) ) {
			$relevant = array_filter(
				$brain['action_history'],
				function ( $a ) use ( $deviation ) {
					return isset( $a['action'] ) && $a['action'] === $deviation['type'];
				}
			);

			if ( ! empty( $relevant ) ) {
				$successes = array_filter( $relevant, function ( $a ) { return ! empty( $a['success'] ); } );
				$adjust    = ( count( $successes ) / count( $relevant ) ) * 20;
			}
		}

		// Boost confidence if this is a known recurring pattern.
		if ( ! empty( $brain['patterns'] ) ) {
			foreach ( $brain['patterns'] as $pattern ) {
				if ( $pattern['type'] === $deviation['type'] && ! empty( $pattern['recurring'] ) ) {
					$adjust += 10;
					break;
				}
			}
		}

		$confidence = min( $base + $adjust, 100 );

		$brain['predictions'][] = array(
			'time'       => time(),
			'type'       => $deviation['type'],
			'confidence' => $confidence,
		);

		// Keep predictions list trimmed.
		if ( count( $brain['predictions'] ) > 200 ) {
			$brain['predictions'] = array_slice( $brain['predictions'], -200 );
		}

		$this->write_json( $this->brain_file, $brain );

		return $confidence;
	}

	/**
	 * Log an action with outcome.
	 *
	 * Only 'prediction' type actions count toward accuracy so that manual
	 * actions (always logged at 100% confidence) do not inflate the score.
	 *
	 * @param string $type       Action type ('prediction' or 'manual').
	 * @param string $action     Action name.
	 * @param float  $confidence Confidence level.
	 * @param bool   $success    Whether action succeeded.
	 */
	public function log_action( $type, $action, $confidence, $success ) {
		$logs = $this->read_json( $this->log_file, array() );

		$logs[] = array(
			'time'       => time(),
			'type'       => $type,
			'action'     => $action,
			'confidence' => $confidence,
			'result'     => $success ? 'success' : 'failed',
		);

		if ( count( $logs ) > $this->max_logs ) {
			$logs = array_slice( $logs, -$this->max_logs );
		}

		$this->write_json( $this->log_file, $logs );

		$brain = $this->get_brain_data();
		$brain['action_history'][] = array(
			'time'    => time(),
			'type'    => $type,
			'action'  => $action,
			'success' => $success,
		);

		if ( count( $brain['action_history'] ) > 500 ) {
			$brain['action_history'] = array_slice( $brain['action_history'], -500 );
		}

		// Only count prediction actions for accuracy — manual ones are always 100%.
		$prediction_history = array_filter(
			$brain['action_history'],
			function ( $a ) { return 'prediction' === ( $a['type'] ?? '' ); }
		);
		$brain['accuracy'] = $this->calculate_accuracy( array_values( $prediction_history ) );

		$this->write_json( $this->brain_file, $brain );
	}

	/**
	 * Calculate accuracy from prediction history only.
	 *
	 * @param array $history Prediction-type action history.
	 * @return float Accuracy percentage (0–100).
	 */
	private function calculate_accuracy( $history ) {
		if ( empty( $history ) ) {
			return 0;
		}
		$successes = array_filter( $history, function ( $a ) { return ! empty( $a['success'] ); } );
		return round( ( count( $successes ) / count( $history ) ) * 100, 1 );
	}

	/**
	 * Get health score (0–100) based on current metrics vs learned baseline.
	 *
	 * @return int Health score.
	 */
	public function get_health_score() {
		$metrics = $this->collect_metrics();
		$brain   = $this->get_brain_data();
		$score   = 100;

		if ( $metrics['load_time'] > 2 ) {
			$score -= 15;
		}
		if ( $metrics['error_count_24h'] > 0 ) {
			$score -= min( $metrics['error_count_24h'] * 5, 30 ); // Cap at -30.
		}
		if ( $metrics['disk_usage'] > 0.9 ) {
			$score -= 20;
		} elseif ( $metrics['disk_usage'] > 0.8 ) {
			$score -= 10;
		}
		if ( $metrics['memory_usage'] > 0.9 ) {
			$score -= 15;
		}

		$accuracy = $brain['accuracy'] ?? 0;
		if ( $accuracy > 0 ) {
			$score += ( $accuracy / 100 ) * 5;
		}

		return max( 0, min( 100, round( $score ) ) );
	}

	/**
	 * Get all brain data.
	 *
	 * @return array Brain data.
	 */
	public function get_brain_data() {
		$data = $this->read_json( $this->brain_file, array() );
		if ( empty( $data ) ) {
			return array(
				'status'         => 'learning',
				'status_message' => __( 'Initializing...', 'sentinel' ),
				'accuracy'       => 0,
				'observations'   => array(),
				'patterns'       => array(),
			);
		}
		return $data;
	}

	/**
	 * Get recent log entries.
	 *
	 * @param int $count Number of entries.
	 * @return array Recent logs (newest first).
	 */
	public function get_recent_logs( $count = 20 ) {
		$logs = $this->read_json( $this->log_file, array() );
		return array_slice( array_reverse( $logs ), 0, $count );
	}

	/**
	 * Prune logs older than 30 days.
	 */
	public function prune_logs() {
		$logs   = $this->read_json( $this->log_file, array() );
		$cutoff = time() - ( 30 * DAY_IN_SECONDS );
		$pruned = array_values(
			array_filter(
				$logs,
				function ( $log ) use ( $cutoff ) { return $log['time'] >= $cutoff; }
			)
		);

		if ( count( $pruned ) !== count( $logs ) ) {
			$this->write_json( $this->log_file, $pruned );
		}
	}

	/**
	 * Get dynamic thresholds, loosened if recent healing has low success rate.
	 *
	 * @param array|null $brain Pre-loaded brain data (optional, avoids double read).
	 * @return array Threshold values.
	 */
	private function get_thresholds( $brain = null ) {
		if ( null === $brain ) {
			$brain = $this->get_brain_data();
		}
		$base = $this->default_thresholds;

		if ( ! empty( $brain['confidence_scores'] ) ) {
			$scores = $brain['confidence_scores'];
			if ( count( $scores ) > 5 ) {
				$recent       = array_slice( $scores, -10 );
				$success_rate = array_sum( array_column( $recent, 'success' ) ) / count( $recent );
				if ( $success_rate < 0.5 ) {
					$base['load_time']        *= 1.2;
					$base['error_rate']       *= 1.2;
					$base['db_size_change']   *= 1.2;
				}
			}
		}

		return $base;
	}

	/**
	 * Measure current page load time via HTTP request to home URL.
	 *
	 * @return float Load time in seconds.
	 */
	private function measure_load_time() {
		$start = microtime( true );
		wp_remote_get(
			home_url(),
			array(
				'timeout'   => 10,
				'blocking'  => true,
				'sslverify' => false,
			)
		);
		return round( microtime( true ) - $start, 3 );
	}

	/**
	 * Count recent PHP errors in debug.log efficiently.
	 *
	 * Reads only the last 200KB of the file to avoid performance issues
	 * on large log files. Counts lines containing today's or yesterday's date.
	 *
	 * @return int Error count.
	 */
	private function count_recent_errors() {
		$log_file = WP_CONTENT_DIR . '/debug.log';
		if ( ! file_exists( $log_file ) ) {
			return 0;
		}

		$read_size = 204800; // 200 KB.
		$file_size = filesize( $log_file );
		$today     = gmdate( 'Y-m-d' );
		$yesterday = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$count     = 0;

		$handle = fopen( $log_file, 'r' );
		if ( ! $handle ) {
			return 0;
		}

		if ( $file_size > $read_size ) {
			fseek( $handle, -$read_size, SEEK_END );
			fgets( $handle ); // Discard first (possibly partial) line.
		}

		while ( ! feof( $handle ) ) {
			$line = fgets( $handle );
			if ( false !== $line && ( false !== strpos( $line, $today ) || false !== strpos( $line, $yesterday ) ) ) {
				$count++;
			}
		}
		fclose( $handle );

		return $count;
	}

	/**
	 * Get current database size in bytes.
	 *
	 * @return int Size in bytes.
	 */
	private function get_db_size() {
		global $wpdb;
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT SUM(data_length + index_length) AS size FROM information_schema.TABLES WHERE table_schema = %s',
				DB_NAME
			)
		);
		return isset( $result->size ) ? (int) $result->size : 0;
	}

	/**
	 * Get disk usage as a ratio (0–1).
	 *
	 * @return float Usage ratio.
	 */
	private function get_disk_usage() {
		$total = disk_total_space( ABSPATH );
		$free  = disk_free_space( ABSPATH );
		if ( $total && $free ) {
			return round( 1 - ( $free / $total ), 4 );
		}
		return 0;
	}

	/**
	 * Get memory usage as a ratio (0–1) relative to PHP memory_limit.
	 *
	 * @return float Usage ratio.
	 */
	private function get_memory_usage() {
		$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		$usage = memory_get_usage( true );
		if ( $limit > 0 ) {
			return round( $usage / $limit, 4 );
		}
		return 0;
	}

	/**
	 * Hash active plugins list for change detection.
	 *
	 * @return string MD5 hash of sorted active plugin paths.
	 */
	private function hash_plugins() {
		$plugins = get_option( 'active_plugins', array() );
		sort( $plugins );
		return md5( wp_json_encode( $plugins ) );
	}

	/**
	 * Detect peak traffic hours from recent comment activity.
	 *
	 * Uses the last 30 days of comments to build a per-hour weight distribution.
	 * Falls back to uniform distribution when no comment data exists.
	 *
	 * @return array 24-element array (index = hour 0–23, value = activity count).
	 */
	private function detect_peak_hours() {
		global $wpdb;

		$hours   = array_fill( 0, 24, 0 );
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT HOUR(comment_date_gmt) AS h, COUNT(*) AS cnt
				 FROM {$wpdb->comments}
				 WHERE comment_date_gmt >= %s
				 GROUP BY h",
				gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) )
			)
		);

		if ( ! empty( $results ) ) {
			foreach ( $results as $row ) {
				$hours[ (int) $row->h ] = (int) $row->cnt;
			}
			return $hours;
		}

		// No comment data — uniform fallback.
		return array_fill( 0, 24, 1 );
	}

	/**
	 * Read JSON file with shared file locking.
	 *
	 * @param string $file     File path.
	 * @param mixed  $fallback Default value if file missing or unreadable.
	 * @return mixed Decoded data or fallback.
	 */
	private function read_json( $file, $fallback = null ) {
		if ( ! file_exists( $file ) ) {
			return $fallback;
		}

		$handle = fopen( $file, 'r' );
		if ( ! $handle ) {
			return $fallback;
		}

		$contents = '';
		if ( flock( $handle, LOCK_SH ) ) {
			$contents = file_get_contents( $file );
			flock( $handle, LOCK_UN );
		}
		fclose( $handle );

		if ( empty( $contents ) ) {
			return $fallback;
		}

		$decoded = json_decode( $contents, true );
		return null === $decoded ? $fallback : $decoded;
	}

	/**
	 * Write JSON file with exclusive file locking.
	 *
	 * @param string $file File path.
	 * @param mixed  $data Data to encode and write.
	 * @return bool True on success, false on failure.
	 */
	private function write_json( $file, $data ) {
		$dir = dirname( $file );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$handle = fopen( $file, 'c+' );
		if ( ! $handle ) {
			return false;
		}

		$result = false;
		if ( flock( $handle, LOCK_EX ) ) {
			ftruncate( $handle, 0 );
			rewind( $handle );
			$result = fwrite( $handle, wp_json_encode( $data, JSON_PRETTY_PRINT ) );
			flock( $handle, LOCK_UN );
		}
		fclose( $handle );

		return false !== $result;
	}
}
