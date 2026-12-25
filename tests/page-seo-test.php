<?php
/**
 * Plain-PHP tests for MSH_SEO_Page_SEO's rules (no WordPress, no PHPUnit).
 * Run: php tests/page-seo-test.php   (exit code 1 on failure)
 */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../msh-seo/includes/class-msh-page-seo.php';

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
check( 'not text does not go back', null === $P::as_it_was( array( 'x' ) ) && null === $P::as_it_was( str_repeat( 'a', 5001 ) ) );

echo $fail ? "$fail failed\n" : "page-seo: all passed\n";
exit( $fail ? 1 : 0 );
