<?php
/**
 * Guardlens Dashboard View
 *
 * @package Guardlens
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap guardlens-dashboard">
	<div class="guardlens-header">
		<img src="<?php echo esc_url( GUARDLENS_PLUGIN_URL . 'assets/guardlens-logo.svg' ); ?>" alt="" class="guardlens-logo">
		<h1><?php esc_html_e( 'Guardlens', 'guardlens' ); ?> <span><?php esc_html_e( 'Your Site Never Sleeps', 'guardlens' ); ?></span></h1>
	</div>

	<?php if ( $result ) : ?>
	<div class="guardlens-result <?php echo esc_attr( 'success' === $result ? 'guardlens-success' : 'guardlens-error' ); ?>">
		<?php echo 'success' === $result ? esc_html__( 'Action completed successfully.', 'guardlens' ) : esc_html__( 'Action failed.', 'guardlens' ); ?>
	</div>
	<?php endif; ?>

	<div class="guardlens-grid">
		<div class="guardlens-card guardlens-status">
			<h2><?php esc_html_e( 'Brain Status', 'guardlens' ); ?></h2>
			<div class="guardlens-status-badge <?php echo esc_attr( $brain['status'] ); ?>">
				<?php echo esc_html( ucfirst( $brain['status'] ) ); ?>
			</div>
			<p><?php echo esc_html( $brain['status_message'] ); ?></p>
		</div>

		<div class="guardlens-card guardlens-score">
			<h2><?php esc_html_e( 'Site Health Score', 'guardlens' ); ?></h2>
			<div class="guardlens-score-ring">
				<span class="guardlens-score-value <?php echo esc_attr( $score < 50 ? 'guardlens-red' : ( $score < 75 ? 'guardlens-amber' : 'guardlens-green' ) ); ?>">
					<?php echo esc_html( $score ); ?>
				</span>
			</div>
		</div>

		<div class="guardlens-card guardlens-accuracy">
			<h2><?php esc_html_e( 'Prediction Accuracy', 'guardlens' ); ?></h2>
			<div class="guardlens-accuracy-value">
				<?php echo esc_html( round( $brain['accuracy'], 1 ) ); ?>%
			</div>
		</div>

		<div class="guardlens-card guardlens-ghost">
			<h2><?php esc_html_e( 'Ghost Mode', 'guardlens' ); ?></h2>
			<div class="guardlens-ghost-status <?php echo esc_attr( $ghost_mode ? 'active' : '' ); ?>">
				<?php echo $ghost_mode ? esc_html__( 'Active', 'guardlens' ) : esc_html__( 'Inactive', 'guardlens' ); ?>
			</div>
			<p><?php esc_html_e( 'Silent healing during low-traffic hours.', 'guardlens' ); ?></p>
		</div>
	</div>

	<div class="guardlens-section">
		<h2><?php esc_html_e( 'Manual Actions', 'guardlens' ); ?></h2>
		<div class="guardlens-actions">
			<form method="post" class="guardlens-form">
				<?php wp_nonce_field( 'guardlens_action', 'guardlens_nonce' ); ?>
				<input type="hidden" name="guardlens_action" value="heal_db">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Clean Database', 'guardlens' ); ?></button>
			</form>

			<form method="post" class="guardlens-form">
				<?php wp_nonce_field( 'guardlens_action', 'guardlens_nonce' ); ?>
				<input type="hidden" name="guardlens_action" value="fix_perms">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Fix Permissions', 'guardlens' ); ?></button>
			</form>

			<form method="post" class="guardlens-form">
				<?php wp_nonce_field( 'guardlens_action', 'guardlens_nonce' ); ?>
				<input type="hidden" name="guardlens_action" value="reset_cron">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Reset Cron', 'guardlens' ); ?></button>
			</form>

			<form method="post" class="guardlens-form">
				<?php wp_nonce_field( 'guardlens_action', 'guardlens_nonce' ); ?>
				<input type="hidden" name="guardlens_action" value="create_snapshot">
				<button type="submit" class="button button-secondary"><?php esc_html_e( 'Create Snapshot', 'guardlens' ); ?></button>
			</form>

			<form method="post" class="guardlens-form">
				<?php wp_nonce_field( 'guardlens_action', 'guardlens_nonce' ); ?>
				<input type="hidden" name="guardlens_action" value="ghost_mode">
				<button type="submit" class="button button-secondary">
					<?php echo $ghost_mode ? esc_html__( 'Disable Ghost Mode', 'guardlens' ) : esc_html__( 'Enable Ghost Mode', 'guardlens' ); ?>
				</button>
			</form>
		</div>
	</div>

	<div class="guardlens-section">
		<h2><?php esc_html_e( 'Time Machine: Snapshots', 'guardlens' ); ?></h2>
		<?php if ( empty( $snapshots ) ) : ?>
			<p><?php esc_html_e( 'No snapshots available.', 'guardlens' ); ?></p>
		<?php else : ?>
		<table class="guardlens-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Snapshot', 'guardlens' ); ?></th>
					<th><?php esc_html_e( 'Type', 'guardlens' ); ?></th>
					<th><?php esc_html_e( 'Size', 'guardlens' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'guardlens' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $snapshots as $snap ) : ?>
				<tr>
					<td><?php echo esc_html( $snap['name'] ); ?></td>
					<td><?php echo esc_html( $snap['type'] ); ?></td>
					<td><?php echo esc_html( size_format( $snap['size'] ) ); ?></td>
					<td>
						<form method="post" class="guardlens-form-inline">
							<?php wp_nonce_field( 'guardlens_action', 'guardlens_nonce' ); ?>
							<input type="hidden" name="guardlens_action" value="restore_snapshot">
							<input type="hidden" name="snapshot" value="<?php echo esc_attr( $snap['name'] ); ?>">
							<button type="submit" class="button button-small" onclick="return confirm('<?php esc_attr_e( 'Restore this snapshot?', 'guardlens' ); ?>')"><?php esc_html_e( 'Restore', 'guardlens' ); ?></button>
						</form>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php endif; ?>
	</div>

	<div class="guardlens-section">
		<h2><?php esc_html_e( 'Action Log', 'guardlens' ); ?></h2>
		<?php if ( empty( $logs ) ) : ?>
			<p><?php esc_html_e( 'No actions recorded yet.', 'guardlens' ); ?></p>
		<?php else : ?>
		<table class="guardlens-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'guardlens' ); ?></th>
					<th><?php esc_html_e( 'Type', 'guardlens' ); ?></th>
					<th><?php esc_html_e( 'Action', 'guardlens' ); ?></th>
					<th><?php esc_html_e( 'Confidence', 'guardlens' ); ?></th>
					<th><?php esc_html_e( 'Result', 'guardlens' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $logs as $log ) : ?>
				<tr class="<?php echo esc_attr( 'success' === $log['result'] ? 'guardlens-row-success' : ( 'failed' === $log['result'] ? 'guardlens-row-failed' : '' ) ); ?>">
					<td><?php echo esc_html( human_time_diff( $log['time'], time() ) . ' ' . __( 'ago', 'guardlens' ) ); ?></td>
					<td><?php echo esc_html( ucfirst( $log['type'] ) ); ?></td>
					<td><?php echo esc_html( $log['action'] ); ?></td>
					<td><?php echo esc_html( round( $log['confidence'], 1 ) ); ?>%</td>
					<td><?php echo esc_html( ucfirst( $log['result'] ) ); ?></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php endif; ?>
	</div>

	<div class="guardlens-footer">
		<p><?php esc_html_e( 'Guardlens runs entirely on your server with zero cloud dependencies.', 'guardlens' ); ?></p>
	</div>
</div>
