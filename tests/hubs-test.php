<?php
/**
 * Plain-PHP tests for MSH_SEO_Hubs: what a visitor sees and where merged articles go (no WordPress, no PHPUnit).
 * Run: php tests/hubs-test.php   (exit code 1 on failure)
 * The whole road, with a real WordPress, is tested from MSH's side: hub-publish-real-wordpress.test.ts.
 */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../msh-seo/includes/class-msh-hubs.php';

$fail = 0;
function check( $label, $cond ) {
	global $fail;
	if ( ! $cond ) {
		++$fail;
		echo "FAIL: $label\n";
	}
}

class WP_Error {
	public $code;
	public function __construct( $code ) { $this->code = $code; }
}
class List_Asked {
	public $set = array();
	public function __construct( public $main, public $one ) {}
	public function is_main_query() { return $this->main; }
	public function is_singular() { return $this->one; }
	public function get( $k ) { return $this->set[ $k ] ?? ''; }
	public function set( $k, $v ) { $this->set[ $k ] = $v; }
}
$now    = 1;
$flags  = array();
$option = array();
$posts  = array( 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four', 9 => 'Hub' );
$hidden = array();
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function esc_attr__( $s ) { return $s; }
function esc_html( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_url( $s ) { return $s; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( $s ) ); }
function wp_parse_url( $u, $part = -1 ) { return parse_url( $u, $part ); }
function get_option( $k, $d ) { global $option; return $option ?: $d; }
function get_post_status( $id ) { global $posts, $hidden; return isset( $posts[ $id ] ) && ! in_array( $id, $hidden, true ) ? 'publish' : 'draft'; }
function get_post_field() { return ''; }
function get_the_title( $id ) { global $posts; return $posts[ $id ]; }
function get_permalink( $id ) { return "https://a.test/blog/p$id/"; }
function url_to_postid( $u ) { return preg_match( '#/blog/p(\d+)/?$#', $u, $m ) ? (int) $m[1] : 0; }
function get_the_ID() { global $now; return $now; }
function get_queried_object_id() { global $now; return $now; }
function flag( $f, $d ) { global $flags; return $flags[ $f ] ?? $d; }
function is_admin() { return flag( 'admin', false ); }
function is_feed() { return flag( 'feed', false ); }
function is_singular() { return flag( 'one', true ); }
function is_front_page() { return flag( 'front', false ); }
function in_the_loop() { return flag( 'loop', true ); }
function is_main_query() { return flag( 'main', true ); }
function doing_filter() { return flag( 'excerpt', false ); }
function post_password_required() { return flag( 'password', false ); }
function did_action() { return flag( 'showing', 0 ); }
$H = 'MSH_SEO_Hubs';

// Merges: one step, never round.
check( 'a chain becomes one step', array( 1 => 3, 2 => 3 ) === $H::resolve_merges( array( 1 => 2, 2 => 3 ) ) );
check( 'two that point at each other', $H::resolve_merges( array( 1 => 2, 2 => 1 ) ) instanceof WP_Error );
check( 'one that points at itself', $H::resolve_merges( array( 1 => 1 ) ) instanceof WP_Error );
check( 'a longer circle, from outside it', $H::resolve_merges( array( 4 => 1, 1 => 2, 2 => 3, 3 => 1 ) ) instanceof WP_Error );

// Links.
$option = array( 'page_id' => 9, 'title' => 'Save $50 & more', 'topics' => array( 'Cost \1 $1' => 2 ), 'posts' => array( 1 => array( 'Cost \1 $1', array( 1, 2, 3, 4 ) ) ), 'merges' => array() );
$text   = '<p>Mine. <a href="/blog/p3">three</a></p>';
$shown  = $H::add_links( $text );
check( 'the article itself is not changed', false !== strpos( $shown, $text ) );
check( 'up to the hub and the topic, in their own words', false !== strpos( $shown, '>Save $50 &amp; more</a> &rsaquo; <a href="https://a.test/blog/p2/">Cost \1 $1</a>' ) );
check( 'sideways: not itself, not one its author linked already', false !== strpos( $shown, '<ul><li><a href="https://a.test/blog/p2/">Two</a></li><li><a href="https://a.test/blog/p4/">Four</a></li></ul>' ) );
check( 'twice is once', $H::add_links( $shown ) === $shown );
foreach ( array( array( 'admin', true ), array( 'feed', true ), array( 'one', false ), array( 'front', true ), array( 'loop', false ), array( 'main', false ), array( 'excerpt', true ), array( 'password', true ) ) as $f ) {
	$flags = array( $f[0] => $f[1] );
	check( "nothing added: {$f[0]}", $text === $H::add_links( $text ) );
}
$flags  = array();
$hidden = array( 4 );
check( 'no link to an article that is not open', false === strpos( $H::add_links( $text ), 'p4' ) );
$hidden = array( 9 );
check( 'the hub is gone: nothing added', $text === $H::add_links( $text ) );
$hidden = array();

// Merged articles.
$option['merges'] = array( 4 => 2 );
check( 'no link to a merged article', false === strpos( $H::add_links( $text ), 'p4' ) );
check( 'an older rule goes straight to the one that stays', 'https://a.test/blog/p2/' === $H::final_address( 'https://a.test/blog/p4/', '/old' ) );
check( 'never back to where the visitor is', '' === $H::final_address( 'https://a.test/blog/p4/', '/blog/p2/' ) );
check( 'other rules stay as they are', 'https://a.test/blog/p3/' === $H::final_address( 'https://a.test/blog/p3/', '/old' ) );
$left_out = function ( $main, $one, $f ) use ( $H ) {
	global $flags;
	$flags = $f;
	$q     = new List_Asked( $main, $one );
	$H::leave_out_merged( $q );
	return array( 4 ) === $q->get( 'post__not_in' );
};
check( 'left out of the main list', $left_out( true, false, array() ) );
check( 'left out of a side list', $left_out( false, false, array( 'showing' => 1 ) ) );
check( 'there for an app', ! $left_out( false, false, array() ) );
check( 'there for the admin', ! $left_out( true, false, array( 'admin' => true ) ) );
$flags = array();
check( 'left out of Rank Math', false === $H::leave_out_entry( array( 'loc' => 'x' ), 'post', (object) array( 'ID' => 4 ) ) && array( 'loc' => 'x' ) === $H::leave_out_entry( array( 'loc' => 'x' ), 'post', (object) array( 'ID' => 3 ) ) );
$option['paths'] = array( '/blog/p4' => 4 );
check( 'deleted, and its address is still known', 4 === $H::deleted_at( '/blog/p4' ) && 0 === $H::deleted_at( '/blog/p5' ) );
check( 'there when asked for by itself', ! $left_out( true, true, array() ) );

echo $fail ? "$fail failed\n" : "hubs: all passed\n";
exit( $fail ? 1 : 0 );
