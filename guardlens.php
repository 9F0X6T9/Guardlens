<?php
/**
 * Plugin Name: Guardlens
 * Description: An autonomous site health guardian that runs entirely locally with zero cloud dependencies.
 * Version:     1.0.1
 * Author:      NinjaWP Studio Team
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: guardlens
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * @package Guardlens
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GUARDLENS_VERSION', '1.0.1' );
define( 'GUARDLENS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GUARDLENS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GUARDLENS_BRAIN_DIR', WP_CONTENT_DIR . '/guardlens-brain/' );
define( 'GUARDLENS_BRAIN_URL', content_url() . '/guardlens-brain/' );

require_once GUARDLENS_PLUGIN_DIR . 'class-guardlens-brain.php';
require_once GUARDLENS_PLUGIN_DIR . 'class-guardlens-healer.php';
/**
 * Class Guardlens_Main
 *
 * Main plugin controller handling activation, admin UI, and cron scheduling.
 *
 * @package Guardlens
 */
class Guardlens_Main {

	/**
	 * Brain instance.
	 *
	 * @var Guardlens_Brain
	 */
	private $brain;

	/**
	 * Healer instance.
	 *
	 * @var Guardlens_Healer
	 */
	private $healer;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->brain  = new Guardlens_Brain();
		$this->healer = new Guardlens_Healer();

		register_activation_hook( __FILE__, array( $this, 'activate' ) );
		register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_bar_menu', array( $this, 'whisper_alerts' ), 100 );
		add_action( 'guardlens_cron_check', array( $this, 'run_health_check' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_notices', array( $this, 'welcome_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );

		// FIX: Track recently activated plugins so disable_recent_plugin() has real data.
		add_action( 'activated_plugin', array( $this->healer, 'track_activated_plugin' ) );
	}

	/**
	 * Activate the plugin.
	 */
	public function activate() {
		if ( ! file_exists( GUARDLENS_BRAIN_DIR ) ) {
			wp_mkdir_p( GUARDLENS_BRAIN_DIR . 'snapshots' );
		}

		$htaccess = GUARDLENS_BRAIN_DIR . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
		}

		$this->brain->init_baseline();
		$this->healer->create_snapshot( 'activation' );

		if ( ! wp_next_scheduled( 'guardlens_cron_check' ) ) {
			wp_schedule_event( time(), 'guardlens_15min', 'guardlens_cron_check' );
		}

		update_option( 'guardlens_activated', time() );
		update_option( 'guardlens_version', GUARDLENS_VERSION );
	}

	/**
	 * Deactivate the plugin.
	 */
	public function deactivate() {
		wp_clear_scheduled_hook( 'guardlens_cron_check' );
	}

	/**
	 * Uninstall the plugin.
	 *
	 * FIX: Use defined('WP_UNINSTALL_PLUGIN') guard instead of current_user_can(),
	 * which is unreliable in the uninstall context (separate process, no user session).
	 * This method is kept for reference; actual uninstall logic is in uninstall.php.
	 */
	public static function uninstall() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			return;
		}

		$brain_dir = GUARDLENS_BRAIN_DIR;
		if ( is_dir( $brain_dir ) ) {
			$files = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $brain_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $files as $file ) {
				if ( $file->isDir() ) {
					rmdir( $file->getRealPath() );
				} else {
					unlink( $file->getRealPath() );
				}
			}
			rmdir( $brain_dir );
		}

		delete_option( 'guardlens_activated' );
		delete_option( 'guardlens_version' );
		delete_option( 'guardlens_welcome_dismissed' );
		delete_option( 'guardlens_ghost_mode' );
	}

	/**
	 * Add admin menu under Tools.
	 */
	public function add_admin_menu() {
		add_management_page(
			__( 'Guardlens Dashboard', 'guardlens' ),
			__( 'Guardlens', 'guardlens' ),
			'manage_options',
			'guardlens',
			array( $this, 'render_dashboard' )
		);
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'tools_page_guardlens' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'guardlens-dashboard', GUARDLENS_PLUGIN_URL . 'css/guardlens-dashboard.css', array(), GUARDLENS_VERSION );
	}

	/**
	 * Add action links on plugins page.
	 *
	 * @param array $links Existing action links.
	 * @return array Modified links.
	 */
	public function action_links( $links ) {
		$settings = '<a href="' . admin_url( 'tools.php?page=guardlens' ) . '">' . __( 'Dashboard', 'guardlens' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * Whisper Alerts: Subtle admin bar color changes based on health score.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Admin bar object.
	 */
	public function whisper_alerts( $wp_admin_bar ) {
		$score = $this->brain->get_health_score();
		$color = 'guardlens-green';
		if ( $score < 50 ) {
			$color = 'guardlens-red';
		} elseif ( $score < 75 ) {
			$color = 'guardlens-amber';
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => 'guardlens-whisper',
				'title' => '<span class="guardlens-whisper-dot ' . esc_attr( $color ) . '"></span> ' . __( 'Guardlens', 'guardlens' ),
				'href'  => admin_url( 'tools.php?page=guardlens' ),
				'meta'  => array( 'title' => __( 'Guardlens Health Status', 'guardlens' ) ),
			)
		);
	}

	/**
	 * Run the scheduled health check.
	 *
	 * Collects metrics, records the observation to update the rolling baseline,
	 * then checks for deviations and triggers healing if confidence is high enough.
	 */
	public function run_health_check() {
		$metrics = $this->brain->collect_metrics();

		// Record observation FIRST so the baseline is always up to date.
		$this->brain->record_observation( $metrics );

		$deviation = $this->brain->analyze_deviation( $metrics );

		if ( $deviation['exceeded'] ) {
			$confidence = $this->brain->calculate_confidence( $deviation );

			if ( $confidence > 75 ) {
				$this->healer->execute_protocol( $deviation['type'], $confidence );
			}

			$this->brain->log_action( 'prediction', $deviation['type'], $confidence, ( $confidence > 75 ) );
		}

		$this->brain->prune_logs();
	}

	/**
	 * Handle manual actions from dashboard.
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['guardlens_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['guardlens_action'] ) );
		check_admin_referer( 'guardlens_action', 'guardlens_nonce' );

		$allowed = array( 'heal_db', 'fix_perms', 'reset_cron', 'create_snapshot', 'restore_snapshot', 'ghost_mode' );
		if ( ! in_array( $action, $allowed, true ) ) {
			return;
		}

		$result = false;
		switch ( $action ) {
			case 'heal_db':
				$result = $this->healer->clean_database();
				break;
			case 'fix_perms':
				$result = $this->healer->fix_permissions();
				break;
			case 'reset_cron':
				$result = $this->healer->reset_cron();
				break;
			case 'create_snapshot':
				$result = $this->healer->create_snapshot( 'manual' );
				break;
			case 'restore_snapshot':
				$snapshot = isset( $_POST['snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['snapshot'] ) ) : '';
				$result   = $this->healer->restore_snapshot( $snapshot );
				break;
			case 'ghost_mode':
				$result = $this->toggle_ghost_mode();
				break;
		}

		$this->brain->log_action( 'manual', $action, 100, $result );
		wp_safe_redirect( admin_url( 'tools.php?page=guardlens&guardlens_result=' . ( $result ? 'success' : 'error' ) ) );
		exit;
	}

	/**
	 * Toggle Ghost Mode.
	 *
	 * @return bool Always true.
	 */
	private function toggle_ghost_mode() {
		$current = get_option( 'guardlens_ghost_mode', false );
		update_option( 'guardlens_ghost_mode', ! $current );
		return true;
	}

	/**
	 * Welcome notice on activation.
	 */
	public function welcome_notice() {
		if ( ! get_option( 'guardlens_activated' ) || get_option( 'guardlens_welcome_dismissed' ) ) {
			return;
		}
		$score = $this->brain->get_health_score();
		?>
		<div class="notice notice-success is-dismissible">
			<p><?php esc_html_e( 'Guardlens is now watching your site.', 'guardlens' ); ?> 
			<strong><?php echo esc_html( sprintf( __( 'Initial Health Score: %s', 'guardlens' ), $score ) ); ?></strong></p>
		</div>
		<?php
		update_option( 'guardlens_welcome_dismissed', true );
	}

	/**
	 * Render the dashboard page.
	 */
	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'guardlens' ) );
		}

		$brain      = $this->brain->get_brain_data();
		$score      = $this->brain->get_health_score();
		$logs       = $this->brain->get_recent_logs( 20 );
		$snapshots  = $this->healer->list_snapshots();
		$ghost_mode = get_option( 'guardlens_ghost_mode', false );
		$result     = isset( $_GET['guardlens_result'] ) ? sanitize_text_field( wp_unslash( $_GET['guardlens_result'] ) ) : '';

		include GUARDLENS_PLUGIN_DIR . 'dashboard-view.php';
	}
}

/**
 * Custom cron interval for Guardlens (every 15 minutes).
 *
 * @param array $schedules Existing schedules.
 * @return array Modified schedules.
 */
add_filter(
	'cron_schedules',
	function ( $schedules ) {
		$schedules['guardlens_15min'] = array(
			'interval' => 900,
			'display'  => __( 'Every 15 Minutes', 'guardlens' ),
		);
		return $schedules;
	}
);

new Guardlens_Main();
