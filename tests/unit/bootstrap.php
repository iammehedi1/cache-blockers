<?php
/**
 * Unit test bootstrap: the pure classes need ABSPATH and nothing else from WordPress.
 *
 * @package CacheBlockers
 */

define( 'ABSPATH', sys_get_temp_dir() . '/cb-unit-wp/' );

require_once __DIR__ . '/wp-stubs.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-token.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-components.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-analyzer.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-tracer.php';
require_once __DIR__ . '/TraceBuilder.php';
