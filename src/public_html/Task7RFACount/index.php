<?php

require_once 'config.php';
require_once 'EchoHelper.php';
// Before css.php, which outputs the page's <head>
EchoHelper::setUpStreaming();
require_once 'css.php';
require_once 'botclasses.php';
require_once 'Helper.php';
require_once 'RFACount.php';
require_once 'WikiAPIWrapper.php';

// https://www.mediawiki.org/wiki/API:Etiquette "Making your requests in series rather than in parallel, by waiting for one request to finish before sending a new request, should result in a safe request rate."
$SECONDS_BETWEEN_API_READS = 0;
// https://en.wikipedia.org/wiki/Wikipedia:Bot_policy#Performance "Bots' editing speed should be regulated in some way; subject to approval, bots doing non-urgent tasks may edit approximately once every ten seconds, while bots doing more urgent tasks may edit approximately once every five seconds."
$SECONDS_BETWEEN_API_EDITS = 10;
// Set to false to help with semi-automated editing (copy pasting from browser to Wikipedia). Set to true to make browser more readable during testing.
$SHORT_WIKICODE_IN_CONSOLE = false;
// When $SHORT_WIKICODE_IN_CONSOLE is set to true, how many characters to display.
$CHARACTERS_TO_ECHO = 3000;
$SHOW_API_READS = true;

ini_set( "display_errors", '1' );
error_reporting( E_ALL );
date_default_timezone_set( 'UTC' );

// Make sure randos can't run the bot. Use !== so that number-like strings such as "1e3" and "1000" don't count as equal, and refuse to run if the password in config.php is blank, so that a blank password can't get in.
$correctPassword = $config['httpAndBashPassword'] ?? '';
if (
	$correctPassword === '' ||
	(
		( $_GET['password'] ?? '' ) !== $correctPassword &&
		( $argv[1] ?? '' ) !== $correctPassword
	)
) {
	die( '?password= or CLI password required' );
}

$h = new Helper();
$eh = new EchoHelper( $h );
$wapi = new WikiAPIWrapper( $config['wikiUsername'], $config['wikiPassword'], $eh );
$rfaCount = new RFACount();

$eh->echoAndFlush( "PHP version: " . PHP_VERSION, 'variable' );

$rfaPageWikitext = $wapi->getpage( 'Wikipedia:Requests for adminship' );
// Don't write a count of 0 just because the page came back blank.
if ( !$rfaPageWikitext ) {
	throw new Exception( 'Wikipedia:Requests for adminship is missing or blank. Not updating the counts.' );
}

$rfaCount->doRFA( $wapi, $rfaPageWikitext );
$rfaCount->doRFB( $wapi, $rfaPageWikitext );

$eh->echoAndFlush( '', 'complete' );
