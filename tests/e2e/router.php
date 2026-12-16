<?php
/**
 * Router for PHP's built-in server: serve static files, run PHP files, send everything else to WordPress.
 *
 * @package CacheBlockers
 */

$cb_root = $_SERVER['DOCUMENT_ROOT'];
$cb_path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ); // phpcs:ignore
if ( is_dir( $cb_root . $cb_path ) && is_file( rtrim( $cb_root . $cb_path, '/' ) . '/index.php' ) ) {
	$cb_path = rtrim( $cb_path, '/' ) . '/index.php';
}
if ( is_file( $cb_root . $cb_path ) ) {
	if ( '.php' !== substr( $cb_path, -4 ) ) {
		return false;
	}
	$_SERVER['SCRIPT_NAME']     = $cb_path;
	$_SERVER['PHP_SELF']        = $cb_path;
	$_SERVER['SCRIPT_FILENAME'] = $cb_root . $cb_path;
	chdir( dirname( $cb_root . $cb_path ) );
	require $cb_root . $cb_path;
	return;
}
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['PHP_SELF']        = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $cb_root . '/index.php';
chdir( $cb_root );
require $cb_root . '/index.php';
