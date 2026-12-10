<?php
/**
 * Plain-PHP tests for MSH_SEO_Redirect_Rules (no WordPress, no PHPUnit).
 * Run: php tests/redirect-rules-test.php   (exit code 1 on failure)
 */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../msh-seo/includes/class-msh-redirect-rules.php';

$fail = 0;
function check( $label, $cond ) {
	global $fail;
	if ( ! $cond ) {
		++$fail;
		echo "FAIL: $label\n";
	}
}
$H = 'example.com';
$R = 'MSH_SEO_Redirect_Rules';

// Validation.
foreach ( array( 'old', '//evil.com/x', 'https://example.com/x', '/', '/a b', '/a#f', '' ) as $bad ) {
	list( , $e ) = $R::clean_from( $bad );
	check( "from rejected: $bad", null !== $e );
}
list( $ok, $e ) = $R::clean_from( '/blog/old-post/' );
check( 'from ok', '/blog/old-post/' === $ok && null === $e );
check( 'code 307 refused', ! $R::build( array( 'from' => '/a', 'to' => '/b', 'code' => 307 ), $H )['ok'] );
check( 'self redirect refused', 'self_redirect' === $R::build( array( 'from' => '/a/', 'to' => '/a', 'code' => 301 ), $H )['reason'] );
check( 'self via absolute url refused', ! $R::build( array( 'from' => '/a', 'to' => 'https://example.com/a/', 'code' => 301 ), $H )['ok'] );
check( 'to javascript refused', ! $R::build( array( 'from' => '/a', 'to' => 'javascript:alert(1)' ), $H )['ok'] );
check( 'to protocol-relative refused', ! $R::build( array( 'from' => '/a', 'to' => '//evil.com' ), $H )['ok'] );
check( 'external to allowed', $R::build( array( 'from' => '/a', 'to' => 'https://other.com/x' ), $H )['ok'] );
check( '410 needs no to', $R::build( array( 'from' => '/gone', 'code' => 410 ), $H )['ok'] );
check( 'default code 301', 301 === $R::build( array( 'from' => '/a', 'to' => '/b' ), $H )['rule']['code'] );

// Chain collapse inside one batch.
$p = $R::plan( array(), array( array( 'from' => '/a', 'to' => '/b' ), array( 'from' => '/b', 'to' => '/c' ) ), $H );
$by = array();
foreach ( $p['upserts'] as $u ) { $by[ $u['from'] ] = $u['to']; }
check( 'batch chain A->C', '/c' === $by['/a'] && '/c' === $by['/b'] );

// Against a stored rule.
$stored = array( array( 'from' => '/b', 'to' => '/c', 'code' => 301, 'managed' => false ) );
$p = $R::plan( $stored, array( array( 'from' => '/a', 'to' => '/b/' ) ), $H );
check( 'stored chain collapses (trailing slash)', '/c' === $p['upserts'][0]['to'] );

// Stored MSH rule re-pointed when its target moves; a person's rule is reported.
$stored = array(
	array( 'from' => '/x', 'to' => '/b', 'code' => 301, 'managed' => true ),
	array( 'from' => '/y', 'to' => 'https://example.com/b', 'code' => 301, 'managed' => false ),
);
$p = $R::plan( $stored, array( array( 'from' => '/b', 'to' => '/c' ) ), $H );
check( 'managed rewritten', 1 === count( $p['rewrites'] ) && '/x' === $p['rewrites'][0]['from'] && '/c' === $p['rewrites'][0]['to'] );
check( 'person rule reported', array( '/y' ) === $p['chains_left'] );

// Loops.
$p = $R::plan( array(), array( array( 'from' => '/a', 'to' => '/b' ), array( 'from' => '/b', 'to' => '/a' ) ), $H );
check( 'two-rule loop: not both accepted', count( $p['upserts'] ) < 2 && 1 <= count( $p['rejected'] ) );
check( 'loop reason', 'loop' === $p['rejected'][0]['reason'] );
$stored = array( array( 'from' => '/b', 'to' => '/a', 'code' => 301, 'managed' => true ) );
$p = $R::plan( $stored, array( array( 'from' => '/a', 'to' => '/b' ) ), $H );
check( 'loop against stored rule', 0 === count( $p['upserts'] ) && 'loop' === $p['rejected'][0]['reason'] );

// 410 is terminal: no collapse through it.
$stored = array( array( 'from' => '/b', 'to' => '', 'code' => 410, 'managed' => true ) );
$p = $R::plan( $stored, array( array( 'from' => '/a', 'to' => '/b' ) ), $H );
check( '410 target kept, flagged', '/b' === $p['upserts'][0]['to'] && array( '/a' ) === $p['gone_targets'] );

// Long chain.
$stored = array();
for ( $i = 1; $i <= 15; $i++ ) { $stored[] = array( 'from' => "/n$i", 'to' => '/n' . ( $i + 1 ), 'code' => 301, 'managed' => false ); }
$p = $R::plan( $stored, array( array( 'from' => '/start', 'to' => '/n1' ) ), $H );
check( 'too-long chain refused', 'chain_too_long' === $p['rejected'][0]['reason'] );

// Last duplicate in a batch wins; bad rules do not stop good ones.
$p = $R::plan( array(), array( array( 'from' => '/a', 'to' => '/b' ), array( 'from' => 'bad' ), array( 'from' => '/a/', 'to' => '/z' ) ), $H );
check( 'duplicate: last wins', 1 === count( $p['upserts'] ) && '/z' === $p['upserts'][0]['to'] && 1 === count( $p['rejected'] ) );

check( 'alt_slash', '/a/' === $R::alt_slash( '/a' ) && '/a' === $R::alt_slash( '/a/' ) && '/a?x=1' === $R::alt_slash( '/a?x=1' ) );

echo $fail ? "$fail failure(s)\n" : "all passed\n";
exit( $fail ? 1 : 0 );
