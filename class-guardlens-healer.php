<?php
/**
 * Guardlens Healer: Self-Repair Actions
 *
 * Handles all auto-heal protocols including database cleanup, permission
 * fixes, cron resets, snapshot management, and memory limit adjustments.
 *
 * @package Guardlens
 */

/**
 * Class Guardlens_Healer
 *
 * Repair actions and snapshot manager.
 *
 * @package Guardlens
 */
class Guardlens_Healer {

	/**
	 * Snapshot directory.
	 *
	 * @var string
	 */
	private $snapshot_dir;

	/**
	 * Maximum snapshots to keep.
	 *
	 * @var int
	 */
	private $max_snapshots = 5;

	/**
	 * Maximum snapshot size in bytes (50MB).
	 *
	 * @var int
	 */
	private $max_snapshot_size = 52428800;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->snapshot_dir = GUARDLENS_BRAIN_DIR . 'snapshots/';
	}

	/**
	 * Execute a heal protocol.
	 *
	 * @param string $type       Protocol type.
	 * @param float  $confidence Confidence level.
	 * @return bool Success.
	 */
	public function execute_protocol( $type, $confidence ) {
		$ghost = get_option( 'guardlens_ghost_mode', false );

		switch ( $type ) {
			case 'load_time':
			case 'memory_usage':
				$result = $this->increase_memory_limit();
				break;

			case 'error_rate':
				$result = $this->disable_recent_plugin();
				break;

			case 'db_size':
			case 'disk_usage':
				$result = $this->clean_database();
				break;

			case 'cron_failure':
				$result = $this->reset_cron();
				break;

			default:
				$result = false;
		}

		// FIX: Always notify admin when Ghost Mode is OFF, or when the heal FAILED
		// regardless of Ghost Mode status (admin must know about failures).
		if ( ! $ghost || ! $result ) {
			$this->notify_admin( $type, $confidence, $result );
		}

		return $result;
	}

	/**
	 * Clean database bloat safely.
	 *
	 * FIX: Replaced the broken transient query (LIKE '%s%' matched almost
	 * everything) with a correct join-based expired transient deletion.
	 *
	 * @return bool Success.
	 */
	public function clean_database() {
		global $wpdb;

		// Delete expired transients only (timeout option exists and is in the past).
		$wpdb->query(
			"DELETE a, b
			 FROM {$wpdb->options} a
			 JOIN {$wpdb->options} b
			   ON b.option_name = REPLACE( a.option_name, '_transient_', '_transient_timeout_' )
			 WHERE a.option_name LIKE '_transient_%'
			   AND b.option_value < UNIX_TIMESTAMP()"
		);

		// Delete transient timeout records with no matching transient value.
		$wpdb->query(
			"DELETE b
			 FROM {$wpdb->options} b
			 LEFT JOIN {$wpdb->options} a
			   ON a.option_name = REPLACE( b.option_name, '_transient_timeout_', '_transient_' )
			 WHERE b.option_name LIKE '_transient_timeout_%'
			   AND a.option_name IS NULL"
		);

		// Remove orphaned post meta (post no longer exists).
		$wpdb->query(
			"DELETE pm
			 FROM {$wpdb->postmeta} pm
			 LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE p.ID IS NULL"
		);

		// Remove orphaned user meta (user no longer exists).
		$wpdb->query(
			"DELETE um
			 FROM {$wpdb->usermeta} um
			 LEFT JOIN {$wpdb->users} u ON u.ID = um.user_id
			 WHERE u.ID IS NULL"
		);

		// Delete spam comments.
		$wpdb->query(
			"DELETE FROM {$wpdb->comments}
			 WHERE comment_type = 'spam' OR comment_approved = 'spam'"
		);

		// Optimize core tables.
		$wpdb->query( "OPTIMIZE TABLE {$wpdb->options}, {$wpdb->posts}, {$wpdb->postmeta}, {$wpdb->comments}" );

		return true;
	}

	/**
	 * Fix file permissions.
	 *
	 * @return bool Success.
	 */
	public function fix_permissions() {
		$wp_filesystem = $this->get_filesystem();
		if ( ! $wp_filesystem ) {
			return false;
		}

		$content_dir = trailingslashit( WP_CONTENT_DIR );
		$iterator    = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $content_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $item ) {
			$path = $item->getPathname();
			if ( $item->isDir() ) {
				$wp_filesystem->chmod( $path, 0755 );
			} else {
				$wp_filesystem->chmod( $path, 0644 );
			}
		}

		return true;
	}

	/**
	 * Reset WordPress cron array.
	 *
	 * FIX: Replaced non-existent _cron_unschedule_event() with wp_clear_scheduled_hook().
	 *
	 * @return bool Success.
	 */
	public function reset_cron() {
		$crons = _get_cron_array();

		// Back up current cron state before resetting.
		update_option( 'cron_backup_' . time(), $crons, false );

		// FIX: wp_clear_scheduled_hook() is the correct WP function.
		// _cron_unschedule_event() does not exist in WordPress core.
		wp_clear_scheduled_hook( 'guardlens_cron_check' );

		$cron_whitelist = array(
			'wp_version_check',
			'wp_update_plugins',
			'wp_update_themes',
			'wp_scheduled_delete',
			'wp_scheduled_auto_draft_delete',
		);

		$new_cron = array();
		if ( is_array( $crons ) ) {
			foreach ( $crons as $timestamp => $hooks ) {
				if ( ! is_array( $hooks ) ) {
					continue;
				}
				foreach ( $hooks as $hook => $hook_info ) {
					if ( in_array( $hook, $cron_whitelist, true ) ) {
						if ( ! isset( $new_cron[ $timestamp ] ) ) {
							$new_cron[ $timestamp ] = array();
						}
						$new_cron[ $timestamp ][ $hook ] = $hook_info;
					}
				}
			}
		}

		_set_cron_array( $new_cron );

		if ( ! wp_next_scheduled( 'guardlens_cron_check' ) ) {
			wp_schedule_event( time(), 'guardlens_15min', 'guardlens_cron_check' );
		}

		return true;
	}

	/**
	 * Increase WordPress memory limit in wp-config.php.
	 *
	 * Only raises the limit if the current effective limit is below 512M,
	 * and only if 512M does not exceed the server's PHP memory_limit.
	 *
	 * @return bool Success.
	 */
	public function increase_memory_limit() {
		$config_file = ABSPATH . 'wp-config.php';
		if ( ! file_exists( $config_file ) ) {
			return false;
		}

		// Check the server's actual PHP limit — WP_MEMORY_LIMIT cannot exceed it.
		$php_limit    = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		$target_bytes = wp_convert_hr_to_bytes( '512M' );
		$target       = ( $php_limit > 0 && $php_limit < $target_bytes ) ? $php_limit : $target_bytes;
		$target_str   = size_format( $target, 0 );
		// Convert size_format output (e.g. "256 MB") to ini-style string.
		$target_str   = str_replace( array( ' MB', ' GB', ' KB' ), array( 'M', 'G', 'K' ), $target_str );

		// Skip if the current WP memory limit is already at or above the target.
		$current = wp_convert_hr_to_bytes( WP_MEMORY_LIMIT );
		if ( $current >= $target_bytes ) {
			return true;
		}

		$contents = file_get_contents( $config_file );
		if ( false === $contents ) {
			return false;
		}

		if ( strpos( $contents, "define( 'WP_MEMORY_LIMIT'" ) !== false ) {
			$contents = preg_replace(
				"/define\(\s*'WP_MEMORY_LIMIT'\s*,\s*'[^']*'\s*\);/",
				"define( 'WP_MEMORY_LIMIT', '{$target_str}' );",
				$contents
			);
		} else {
			$contents = str_replace(
				"/* That's all, stop editing!",
				"define( 'WP_MEMORY_LIMIT', '{$target_str}' );\n\n/* That's all, stop editing!",
				$contents
			);
		}

		// Back up wp-config.php once before first modification.
		if ( ! file_exists( $config_file . '.sentinel-backup' ) ) {
			copy( $config_file, $config_file . '.sentinel-backup' );
		}

		$wp_filesystem = $this->get_filesystem();
		if ( $wp_filesystem ) {
			return $wp_filesystem->put_contents( $config_file, $contents, FS_CHMOD_FILE );
		}

		return false;
	}

	/**
	 * Disable the most recently activated plugin on error spikes.
	 *
	 * FIX: The recent-plugin.txt file is now actually written via the
	 * track_activated_plugin() method, which hooks into 'activated_plugin'.
	 *
	 * @return bool Success.
	 */
	private function disable_recent_plugin() {
		$active = get_option( 'active_plugins', array() );
		if ( empty( $active ) ) {
			return false;
		}

		$recent_file = GUARDLENS_BRAIN_DIR . 'recent-plugin.txt';
		if ( file_exists( $recent_file ) ) {
			$recent_plugin = trim( file_get_contents( $recent_file ) );
			if ( $recent_plugin && in_array( $recent_plugin, $active, true ) ) {
				deactivate_plugins( $recent_plugin, true );
				return true;
			}
		}

		// Fallback: disable the last item in the active plugins list,
		// being careful never to disable Guardlens itself.
		$last = end( $active );
		if ( $last && 'sentinel/sentinel.php' !== $last ) {
			deactivate_plugins( $last, true );
			return true;
		}

		return false;
	}

	/**
	 * Track the most recently activated plugin by writing its path to a file.
	 *
	 * This method is called from the 'activated_plugin' action hook registered
	 * in Guardlens_Main so that disable_recent_plugin() always has accurate data.
	 *
	 * @param string $plugin Path to the activated plugin file (relative to plugins dir).
	 */
	public function track_activated_plugin( $plugin ) {
		if ( ! is_dir( GUARDLENS_BRAIN_DIR ) ) {
			wp_mkdir_p( GUARDLENS_BRAIN_DIR );
		}
		file_put_contents( GUARDLENS_BRAIN_DIR . 'recent-plugin.txt', sanitize_text_field( $plugin ), LOCK_EX );
	}

	/**
	 * Create a snapshot backup.
	 *
	 * @param string $type Snapshot type.
	 * @return bool Success.
	 */
	public function create_snapshot( $type = 'manual' ) {
		if ( ! is_dir( $this->snapshot_dir ) ) {
			wp_mkdir_p( $this->snapshot_dir );
		}

		$name      = 'snapshot-' . gmdate( 'Y-m-d-H-i-s' ) . '-' . $type;
		$snap_file = $this->snapshot_dir . $name . '.json';

		$data = array(
			'timestamp'      => time(),
			'type'           => $type,
			'brain'          => $this->read_brain(),
			'active_plugins' => get_option( 'active_plugins', array() ),
			'options'        => $this->get_core_options(),
		);

		$encoded = wp_json_encode( $data, JSON_PRETTY_PRINT );
		if ( strlen( $encoded ) > $this->max_snapshot_size ) {
			return false;
		}

		$result = file_put_contents( $snap_file, $encoded, LOCK_EX );

		if ( false !== $result ) {
			$this->rotate_snapshots();
		}

		return false !== $result;
	}

	/**
	 * Restore from a snapshot.
	 *
	 * FIX: Added real path validation to prevent path traversal attacks.
	 * sanitize_file_name() alone does not block '../../' style paths.
	 *
	 * @param string $name Snapshot name.
	 * @return bool Success.
	 */
	public function restore_snapshot( $name ) {
		$safe_name = sanitize_file_name( $name );
		$file      = $this->snapshot_dir . $safe_name . '.json';

		// FIX: Resolve the real path and confirm it is inside snapshot_dir.
		$real_file    = realpath( $file );
		$real_snap_dir = realpath( $this->snapshot_dir );

		if ( ! $real_file || ! $real_snap_dir ) {
			return false;
		}

		if ( 0 !== strpos( $real_file, trailingslashit( $real_snap_dir ) ) ) {
			return false; // Path traversal attempt detected.
		}

		$data = json_decode( file_get_contents( $real_file ), true );
		if ( empty( $data ) || empty( $data['brain'] ) ) {
			return false;
		}

		if ( ! empty( $data['active_plugins'] ) ) {
			update_option( 'active_plugins', array_map( 'sanitize_text_field', $data['active_plugins'] ) );
		}

		if ( ! empty( $data['options'] ) && is_array( $data['options'] ) ) {
			foreach ( $data['options'] as $key => $value ) {
				update_option( sanitize_key( $key ), $value );
			}
		}

		$brain_file = GUARDLENS_BRAIN_DIR . 'brain.json';
		file_put_contents( $brain_file, wp_json_encode( $data['brain'], JSON_PRETTY_PRINT ), LOCK_EX );

		return true;
	}

	/**
	 * List available snapshots.
	 *
	 * @return array Snapshots.
	 */
	public function list_snapshots() {
		$snapshots = array();

		if ( ! is_dir( $this->snapshot_dir ) ) {
			return $snapshots;
		}

		$files = glob( $this->snapshot_dir . 'snapshot-*.json' );
		if ( ! $files ) {
			return $snapshots;
		}

		rsort( $files );

		foreach ( $files as $file ) {
			$name  = basename( $file, '.json' );
			$parts = explode( '-', $name );
			$type  = end( $parts );

			$snapshots[] = array(
				'name' => $name,
				'type' => $type,
				'size' => filesize( $file ),
			);
		}

		return $snapshots;
	}

	/**
	 * Notify admin of heal action via email.
	 *
	 * @param string $type       Protocol type.
	 * @param float  $confidence Confidence level.
	 * @param bool   $success    Action result.
	 */
	private function notify_admin( $type, $confidence, $success ) {
		$subject = sprintf( '[Guardlens] %s: %s', $success ? __( 'Healed', 'sentinel' ) : __( 'Failed', 'sentinel' ), $type );
		$message = sprintf(
			__( "Guardlens detected an issue and attempted to heal it.\n\nType: %s\nConfidence: %.1f%%\nResult: %s\nTime: %s\n\nReview: %s", 'sentinel' ),
			$type,
			$confidence,
			$success ? __( 'Success', 'sentinel' ) : __( 'Failed', 'sentinel' ),
			gmdate( 'Y-m-d H:i:s' ),
			admin_url( 'tools.php?page=sentinel' )
		);

		$admin_email = get_option( 'admin_email' );
		wp_mail( $admin_email, $subject, $message );
	}

	/**
	 * Rotate snapshots, keeping only the most recent N files.
	 */
	private function rotate_snapshots() {
		$files = glob( $this->snapshot_dir . 'snapshot-*.json' );
		if ( ! $files || count( $files ) <= $this->max_snapshots ) {
			return;
		}

		usort(
			$files,
			function ( $a, $b ) {
				return filemtime( $a ) - filemtime( $b );
			}
		);

		$to_delete = array_slice( $files, 0, count( $files ) - $this->max_snapshots );
		foreach ( $to_delete as $file ) {
			if ( is_writable( $file ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * Read brain data file.
	 *
	 * @return array Brain data.
	 */
	private function read_brain() {
		$file = GUARDLENS_BRAIN_DIR . 'brain.json';
		if ( ! file_exists( $file ) ) {
			return array();
		}

		$data = json_decode( file_get_contents( $file ), true );
		return null === $data ? array() : $data;
	}

	/**
	 * Get core WordPress options for snapshot.
	 *
	 * @return array Options.
	 */
	private function get_core_options() {
		$core = array(
			'active_plugins',
			'template',
			'stylesheet',
			'permalink_structure',
			'cron',
			'siteurl',
			'home',
		);

		$options = array();
		foreach ( $core as $key ) {
			$options[ $key ] = get_option( $key );
		}

		return $options;
	}

	/**
	 * Get WordPress filesystem instance.
	 *
	 * @return WP_Filesystem_Base|null Filesystem object or null on failure.
	 */
	private function get_filesystem() {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}

		return $wp_filesystem;
	}
}
