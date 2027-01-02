<?php
/**
 * Plain-PHP tests for MSH_SEO_Article_SEO (no WordPress, no PHPUnit).
 * Run: php tests/article-seo-test.php   (exit code 1 on failure)
 */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../msh-seo/includes/class-msh-page-seo.php';
require __DIR__ . '/../msh-seo/includes/class-msh-article-seo.php';

$others = array();
$meta   = array();
class MSH_SEO_Conflicts { public static function detected() { global $others; return $others; } }
function get_post_meta( $id, $key ) { global $meta; return $meta[ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { global $meta; $meta[ $key ] = $value; }
function wp_slash( $v ) { return $v; }

$fail = 0;
function check( $label, $cond ) {
	global $fail;
	if ( ! $cond ) {
		++$fail;
		echo "FAIL: $label\n";
	}
}
$A = 'MSH_SEO_Article_SEO';

$A::copy( 1, array( 'title' => 'One' ) );
check( 'alone: nothing copied', array() === $meta );

foreach ( array( 'Yoast SEO' => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ), 'Rank Math SEO' => array( 'rank_math_title', 'rank_math_description' ) ) as $name => $keys ) {
	$others = array( $name );
	$meta   = array();
	$A::copy( 1, array( 'title' => 'One', 'description' => 'First words.' ) );
	check( "$name: empty fields are filled", 'One' === $meta[ $keys[0] ] && 'First words.' === $meta[ $keys[1] ] );
	$A::copy( 1, array( 'title' => 'Two' ) );
	check( "$name: MSH's own words follow a rewrite", 'Two' === $meta[ $keys[0] ] && 'First words.' === $meta[ $keys[1] ] );
	$meta[ $keys[0] ] = 'Written by the owner';
	$A::copy( 1, array( 'title' => 'Three', 'description' => 'New words.' ) );
	check( "$name: the owner's words stay", 'Written by the owner' === $meta[ $keys[0] ] && 'New words.' === $meta[ $keys[1] ] );
	$meta = array();
	$A::copy( 1, array( 'title' => 'Page %%title%%', 'description' => '' ) );
	check( "$name: variables and empty words are not written", array() === $meta );
}
$others = array( 'SEOPress' );
$meta   = array();
$A::copy( 1, array( 'title' => 'One' ) );
check( 'another plugin: nothing', array() === $meta );

echo $fail ? "$fail failed\n" : "all passed\n";
exit( $fail ? 1 : 0 );
