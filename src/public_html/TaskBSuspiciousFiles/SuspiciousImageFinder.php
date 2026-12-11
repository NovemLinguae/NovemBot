<?php

// https://novem-bot.toolforge.org/TaskBSuspiciousFiles/SuspiciousImageFinder.php?password=

// TODO: dependency inject foreign classes: wikipedia and PDO
// TODO: to solve out of memory errors, can probably just create a ToolForge webservice with more memory: webservice --mem=2g or similar

// Note: SDZeroBot's {{Database report}} template is a good option to replace this kind of bot (a bot that runs an SQL query and then prints a result somewhere). Example: https://en.wikipedia.org/wiki/User:Minorax/upf

include "botclasses.php";
include "config.php";

class SuspiciousImageFinder {
	protected $get;
	protected $http_get_password;
	protected $argv;
	protected $wiki_username;
	protected $wiki_password;
	protected $databaseConfigFile;
	protected $enwiki;
	protected $wikiAPI;

	public function execute( $get, $http_get_password, $argv, $wiki_username, $wiki_password, $databaseConfigFile ) {
		$this->get = $get;
		$this->http_get_password = $http_get_password;
		$this->argv = $argv;
		$this->wiki_username = $wiki_username;
		$this->wiki_password = $wiki_password;
		$this->databaseConfigFile = $databaseConfigFile;

		$this->setHeader();
		$this->setErrorReporting();
		$this->checkPermissions();
		$this->printPHPVersion();
		$this->connectToSQLDatabases();
		$i = 1;
		$filesMatchingCriteria = '';
		// Keep going until the database runs out of files. Don't stop just because a batch had no matches, or files in later batches would never get checked.
		while ( true ) {
			$filesToCheck = $this->getFiles( $i );
			if ( !$filesToCheck ) {
				break;
			}
			$result = $this->checkFiles( $filesToCheck );
			$this->echoAndFlush( "\n\nResult: " . var_export( $result, true ) );
			$filesMatchingCriteria .= $result;
			$i++;
		}
		$this->logInToWikipedia();
		// 'User:Minorax/files'
		$this->makeEdit( $filesMatchingCriteria, 'User:NovemBot/files' );
		$this->echoAndFlush( "\n\nAll done!" );
	}

	private function setHeader() {
		header( 'Content-Type: text/plain; charset=utf-8' );
		// Ask any nginx proxy in front of the tool not to buffer the response
		header( 'X-Accel-Buffering: no' );
		// Stop browsers from holding back the start of a text/plain page while they guess its content type
		header( 'X-Content-Type-Options: nosniff' );
		// Turn off PHP's own output buffering (output_buffering = 4096 in php.ini), which would hold back the first 4 KB of output. On Toolforge, streaming also needs `server.stream-response-body = 2` in ~/.lighttpd.conf (see src/.lighttpd.conf).
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		ob_implicit_flush( true );
	}

	private function setErrorReporting() {
		ini_set( "display_errors", 1 );
		error_reporting( E_ALL );
	}

	private function checkPermissions() {
		// Use !== so that number-like strings such as "1e3" and "1000" don't count as equal, and refuse to run if the password in config.php is blank, so that a blank password can't get in.
		$correctPassword = $this->http_get_password;
		if (
			!is_string( $correctPassword ) ||
			$correctPassword === '' ||
			(
				( $this->get['password'] ?? '' ) !== $correctPassword &&
				( $this->argv[1] ?? '' ) !== $correctPassword
			)
		) {
			die( 'Invalid password.' );
		}
	}

	private function printPHPVersion() {
		$this->echoAndFlush( "PHP version: " . PHP_VERSION );
	}

	private function echoAndFlush( $str ) {
		echo $str;
		flush();
	}

	private function connectToSQLDatabases() {
		// Must use database_p. database will not work.
		$this->enwiki = new PDO( "mysql:host=enwiki.analytics.db.svc.wikimedia.cloud;dbname=enwiki_p", $this->databaseConfigFile['user'], $this->databaseConfigFile['password'] );
		// Throw on any SQL error. Otherwise a failed query quietly returns no rows, and the bot publishes a partial list.
		$this->enwiki->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	}

	private function getFiles( $i ) {
		$this->echoAndFlush( "\n\nGenerating list of files to check (batch $i)..." );
		// due to PHP running out of memory
		$limit = 30000;
		$offset = ( $i - 1 ) * $limit;
		$this->echoAndFlush( "\nLimit: $limit\nOffset: $offset" );
		$query = $this->enwiki->prepare( "
			SELECT img_name, img_metadata
			FROM categorylinks
			JOIN page ON page_id = cl_from
			JOIN image ON img_name = page_title
			LEFT JOIN actor_image ON actor_id = img_actor
			LEFT JOIN user ON user_id = actor_user
			WHERE cl_to = 'Self-published_work'
				AND cl_from IN (
					SELECT cl_from
					FROM categorylinks
					WHERE cl_to = 'All_free_media'
				)
				AND user_name NOT IN (
					'Orange Suede Sofa',
					'Centpacrr',
					'Locke Cole',
					'Atsme',
					'Patrickroque01',
					'Xaosflux',
					'Wilderf353'
				)
			ORDER BY img_name ASC
			LIMIT $limit
			OFFSET $offset
		" );
		$query->execute();
		return $query->fetchAll();
	}

	private function checkFiles( $filesToCheck ) {
		$this->echoAndFlush( "\n\nChecking files. This may take awhile..." );
		$result = '';
		foreach ( $filesToCheck as $key => $file ) {
			$fileName = $file['img_name'];

			// Strangely, img_metadata can be stored as either PHP serialized, or JSON. We need to decode one, see if that fails, then try to decode the other.
			// allowed_classes => false stops unserialize() from creating objects, which could run code in their __destruct() or __wakeup() methods. Metadata is only ever arrays and strings, so nothing is lost.
			$metaData = @unserialize( $file['img_metadata'], [ 'allowed_classes' => false ] );
			if ( !is_array( $metaData ) || !$metaData ) {
				$metaData = json_decode( $file['img_metadata'], true );
			}

			$author = $metaData['Artist'] ?? '';
			$copyrightHolder = $metaData['Copyright'] ?? '';
			if ( is_array( $copyrightHolder ) ) {
				$copyrightHolder = '';
			}
			$copyrightHolderContainsYear = preg_match( "/\d{4}/", $copyrightHolder );

			if (
				( $author || $copyrightHolder ) &&
				$author !== 'Picasa' &&
				!$copyrightHolderContainsYear
			) {
				$result .= "\n# [[:File:$fileName]]";
			}
		}
		return $result;
	}

	private function logInToWikipedia() {
		$this->wikiAPI = new wikipedia();
		$this->wikiAPI->quiet = true;
		// Format per https://foundation.wikimedia.org/wiki/Policy:Wikimedia_Foundation_User-Agent_Policy : <client name>/<version> (<contact information>) <library name>. Give the contact information as (wikipedia:en; User:NovemBot), with no URL anywhere in the string. Wikimedia's CDN rate limits bots by the contact information in their user agent, and it prefers a URL over a username, but it cuts URLs off at the first colon, so https://en.wikipedia.org/wiki/User:NovemBot would share a rate limit with every bot that links to an English Wikipedia user page. See modules/profile/files/cache/contact_info.lua in operations/puppet.
		$this->wikiAPI->http->useragent = 'NovemBot-TaskB/1.0 (wikipedia:en; User:NovemBot) botclasses.php';
		$this->wikiAPI->login( $this->wiki_username, $this->wiki_password );
	}

	private function makeEdit( $wikicode, $pageTitle ) {
		$this->wikiAPI->edit(
			$pageTitle,
			$wikicode,
			'NovemBot Task B'
		);
	}

}

$workingDirectory = posix_getpwuid( posix_getuid() );
$databaseConfigFile = parse_ini_file( $workingDirectory['dir'] . "/replica.my.cnf" );
$sff = new SuspiciousImageFinder();
$sff->execute( $_GET, $config['httpAndBashPassword'], $argv, $config['wikiUsername'], $config['wikiPassword'], $databaseConfigFile );
