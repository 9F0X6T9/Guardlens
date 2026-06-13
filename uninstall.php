<?php
/**
 * Guardlens uninstall script.
 *
 * @package Guardlens
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$brain_dir = WP_CONTENT_DIR . '/guardlens-brain/';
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
