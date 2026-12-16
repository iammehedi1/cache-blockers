<?php
/**
 * PHP page template for /theme-vary/. Block themes still use a PHP template when no block template matches.
 *
 * @package CacheBlockers\Fixtures
 */

header( 'Vary: Cookie' );
?><!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo( 'charset' ); ?>"><?php wp_head(); ?></head>
<body <?php body_class(); ?>>
<?php
while ( have_posts() ) {
	the_post();
	the_title( '<h1>', '</h1>' );
	the_content();
}
wp_footer();
?>
</body>
</html>
