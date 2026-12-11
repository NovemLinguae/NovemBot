<?php

// don't put use statements up here, or it generates a PHP warning

class Controller {
	protected $enwiki;
	protected $metawiki;
	protected $centralauth;
	protected $userList;
	protected $wp;
	protected $wikiUsername;
	protected $wikiPassword;

	/**
	 * @param PDO $enwiki
	 * @param PDO $metawiki
	 * @param PDO $centralauth
	 * @param UserList $userList
	 * @param wikipedia $wp
	 * @param string $wikiUsername
	 * @param string $wikiPassword
	 */
	public function __construct( $enwiki, $metawiki, $centralauth, $userList, $wp, $wikiUsername, $wikiPassword ) {
		$this->enwiki = $enwiki;
		$this->metawiki = $metawiki;
		$this->centralauth = $centralauth;
		$this->userList = $userList;
		$this->wp = $wp;
		$this->wikiUsername = $wikiUsername;
		$this->wikiPassword = $wikiPassword;
	}

	public function addCentralAuthUsers( $permission ) {
		View::print( "Get $permission\n" );
		$data = Query::getGlobalUsersWithPerm( $permission, $this->centralauth );
		$this->userList->addUsers( $data, $permission );
		View::print( "Done!\n" );
	}

	public function addMetaUsers( $permission ) {
		View::print( "Get $permission\n" );
		$data = Query::getUsersWithPerm( $permission, $this->metawiki );
		$this->userList->addUsers( $data, $permission );
		View::print( "Done!\n" );
	}

	public function addEnwikiUsers( $permission ) {
		View::print( "Get $permission\n" );
		$data = Query::getUsersWithPerm( $permission, $this->enwiki );
		$this->userList->addUsers( $data, $permission );
		View::print( "Done!\n" );
	}

	public function addFormerAdmins() {
		View::print( "Get formeradmins\n" );
		$data1 = Query::getAllAdminsEverEnwiki( $this->enwiki );
		$data2 = Query::getAllAdminsEverMetawiki( $this->metawiki );
		$data = array_merge( $data1, $data2 );
		$this->userList->addUsers( $data, 'formeradmin' );
		View::print( "Done!\n" );
	}

	public function addEnwikiUsersByEditCount( $permission, $minimumEditCount ) {
		View::print( "Get $permission\n" );
		$data = Query::getUsersWithEditCount( $minimumEditCount, $this->enwiki );
		$this->userList->addUsers( $data, $permission );
		View::print( "Done!\n" );
	}

	public function logIn() {
		View::print( "\nLogging in...\n" );
		// Format per https://foundation.wikimedia.org/wiki/Policy:Wikimedia_Foundation_User-Agent_Policy : <client name>/<version> (<contact information>) <library name>. Give the contact information as (wikipedia:en; User:NovemBot), with no URL anywhere in the string. Wikimedia's CDN rate limits bots by the contact information in their user agent, and it prefers a URL over a username, but it cuts URLs off at the first colon, so https://en.wikipedia.org/wiki/User:NovemBot would share a rate limit with every bot that links to an English Wikipedia user page. See modules/profile/files/cache/contact_info.lua in operations/puppet.
		$this->wp->http->useragent = 'NovemBot-TaskA/1.0 (wikipedia:en; User:NovemBot) botclasses.php';
		$this->wp->login( $this->wikiUsername, $this->wikiPassword );
		View::print( "Done!\n" );
	}

	/**
	 * @param string $permission
	 * @param string $enwikiNamespaceAndPage
	 */
	public function addUsersFromEnwikiJsonPage( $permission, $enwikiNamespaceAndPage ) {
		View::print( "\nGet $permission\n" );
		$data = $this->wp->getpage( $enwikiNamespaceAndPage );
		if ( !$data ) {
			throw new Exception( "API error. Couldn't get the data we needed from wiki page $enwikiNamespaceAndPage. Maybe Wikipedia is down? Abort this particular update since continuing would result in some users missing from the dataset." );
			return;
		}
		$data = json_decode( $data, true );
		$this->userList->addProperlyFormatted( $data, $permission );
		View::print( "...done.\n" );
	}

	public function writeUpdate() {
		View::print( "\nWriting data to User:NovemBot subpage...\n" );
		$page_contents = $this->userList->getAllJson();
		if ( strlen( $page_contents ) < 1000000 ) {
			View::print( "...Error: User list size is less than 1 million bytes. This means one of our SQL queries returned blank instead of its actual data. Aborting.\n" );
			return;
		}
		$this->wp->edit(
			'User:NovemBot/userlist.js',
			$page_contents,
			'Update list of users who have permissions (NovemBot Task A)'
		);
		View::print( "...done.\n" );
	}
}
