<?php

class Database {
	public static function create( $databaseName ) {
		// get database credentials
		// TODO: inject these globals
		$ts_pw = posix_getpwuid( posix_getuid() );
		$ts_mycnf = parse_ini_file( $ts_pw['dir'] . "/replica.my.cnf" );

		// Must use database_p. database will not work.
		$pdo = new PDO( "mysql:host=$databaseName.analytics.db.svc.wikimedia.cloud;dbname={$databaseName}_p", $ts_mycnf['user'], $ts_mycnf['password'] );

		// Throw on any SQL error. Otherwise a failed query quietly returns no rows, and that group of users goes missing from userlist.js.
		$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );

		return $pdo;
	}
}
