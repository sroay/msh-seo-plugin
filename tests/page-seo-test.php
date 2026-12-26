<?php
/**
 * Plain-PHP tests for MSH_SEO_Page_SEO's rules (no WordPress, no PHPUnit).
 * Run: php tests/page-seo-test.php   (exit code 1 on failure)
 */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../msh-seo/includes/class-msh-page-seo.php';
require __DIR__ . '/../msh-seo/includes/class-msh-meta-tags.php';

$fail = 0;
function check( $label, $cond ) {
	global $fail;
	if ( ! $cond ) {
		++$fail;
		echo "FAIL: $label\n";
	}
}
$P = 'MSH_SEO_Page_SEO';

// Whose fields reach the page.
check( 'alone: own fields', '_msh_seo_title' === $P::fields_for( array() )[1] );
check( 'Yoast: its fields', array( 'Yoast SEO', '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ) === $P::fields_for( array( 'Yoast SEO' ) ) );
check( 'Rank Math: its fields', array( 'Rank Math SEO', 'rank_math_title', 'rank_math_description' ) === $P::fields_for( array( 'Rank Math SEO' ) ) );
check( 'other plugin: nothing', null === $P::fields_for( array( 'SEOPress' ) ) );
check( 'two plugins: nothing', null === $P::fields_for( array( 'Yoast SEO', 'Rank Math SEO' ) ) );
check( 'by name: the fields the words came from', $P::fields_for( array() ) === $P::fields_named( 'MSH SEO' ) && 'rank_math_title' === $P::fields_named( 'Rank Math SEO' )[1] );
check( 'by name: none for another plugin', null === $P::fields_named( 'SEOPress' ) && null === $P::fields_named( array( 'x' ) ) );

// Words fit to save.
check( 'plain words kept', 'My Apps | Chetan Sroay' === $P::clean( '  My Apps |  Chetan Sroay ' ) );
check( 'a percentage is not a variable', '50% off, 20% more' === $P::clean( '50% off, 20% more' ) );
check( 'empty stays empty', '' === $P::clean( '   ' ) );
check( 'markup refused', null === $P::clean( 'Hi <script>' ) );
check( 'template variable refused', null === $P::clean( 'Page %sitename%' ) );
check( 'Yoast variable refused', null === $P::clean( 'Page %%title%%' ) );
check( 'Rank Math variable with argument refused', null === $P::clean( 'Page %customfield(x)%' ) );
check( 'too long refused', null === $P::clean( str_repeat( 'a', 321 ) ) );
check( 'not text refused', null === $P::clean( array( 'x' ) ) );
check( 'accents count as one', null !== $P::clean( str_repeat( 'é', 320 ) ) );

// Old words go back as they were.
check( 'a long old description goes back', str_repeat( 'a ', 300 ) === $P::as_it_was( str_repeat( 'a ', 300 ) ) );
check( 'old words with a sign go back', 'Shop > Cakes' === $P::as_it_was( 'Shop > Cakes' ) );
check( 'old Yoast variables go back', '%%title%% %%sep%% %%sitename%%' === $P::as_it_was( '%%title%% %%sep%% %%sitename%%' ) );
check( 'very long old words go back too', str_repeat( 'a', 20000 ) === $P::as_it_was( str_repeat( 'a', 20000 ) ) );
check( 'not text does not go back', null === $P::as_it_was( array( 'x' ) ) );

// Variables of Yoast SEO and Rank Math in imported words.
$meta = array();
function get_post_meta( $id, $key ) { global $meta; return $meta[ $key ] ?? ''; }
function get_the_title() { return 'Baker&#8217;s <em>bread</em>'; }
function get_bloginfo( $what ) { return 'name' === $what ? 'Bed &amp; Bread' : ''; }
function wp_date( $f ) { return gmdate( $f ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( $s ) ); }
foreach ( array(
	'Plumber in Leeds %%sep%% %%sitename%%' => 'Plumber in Leeds - Bed & Bread',
	'%title% %page% %sep% %sitename%'       => "Baker\u{2019}s bread - Bed & Bread",
	'%%sitename%% %%sep%% %%sitedesc%%'     => 'Bed & Bread',
	'Prices %currentyear%'                  => 'Prices ' . gmdate( 'Y' ),
	'%%primary_category%% cakes'            => '',
	'Cakes %customfield(x)%'                => '',
	'50% off, 20% more -'                   => '50% off, 20% more -',
	'Plain - words'                         => 'Plain - words',
	// All in One SEO's codes, and hashtags that look like some of them.
	'#post_title #separator_sa #tagline'    => "Baker\u{2019}s bread",
	'#site_title #category'                 => '',
	'Shop our #categories'                  => 'Shop our #categories',
	'New mugs. #ceramics #tagline'          => 'New mugs. #ceramics #tagline',
	// A box somebody emptied with the space bar.
	' '                                     => '',
	''                                      => '',
) as $raw => $shown ) {
	$meta['_msh_seo_title'] = $raw;
	check( "words: $raw", $shown === MSH_SEO_Meta_Tags::words( 1, '_msh_seo_title' ) );
}

// Garbled text: two words stuck together. A capital in one word and a long other word are no fault.
$T = 'MSH_SEO_Meta_Tags';
foreach ( array(
	'Learn how to track competitor pricing for B2B SaaS, and update battlecards automatically.',
	'Master your pricing engine with this B2B SaaS implementation guide.',
	'WordPress websites for professionals in Leith.',
	"McDonald's, YouTube and LinkedIn, uncategorized",
	'',
) as $fine ) {
	check( "not garbled: $fine", ! $T::is_garbled( $fine ) );
}
foreach ( array( 'Work HarderIntelligent tools', 'Get startedautomaticallyToday', 'Our professionalsGet in touch', 'homeServicesAboutUs' ) as $stuck ) {
	check( "garbled: $stuck", $T::is_garbled( $stuck ) );
}

echo $fail ? "$fail failed\n" : "page-seo: all passed\n";
exit( $fail ? 1 : 0 );
