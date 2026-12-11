#!/usr/bin/env node
/*
 * Deploys NovemBot to Toolforge:
 *   1. Prompt for the SSH key passphrase
 *   2. Check that the local files to upload exist (including the gitignored password files), and that no config.php has test settings turned on ($TEST_PAGES not empty, or $READ_ONLY_TEST_MODE = true)
 *   3. SSH into login.toolforge.org and `become` the tool account
 *   4. Delete ~/error.log, ~/task-*.* and everything in ~/public_html/
 *   5. Upload src/task-*.sh and src/.lighttpd.conf to ~/ and src/public_html/* to ~/public_html/
 *   6. chmod 0600 the password files (config.php) so only the tool account can read them
 *   7. chmod 0700 the .sh files so they can execute, and so only the tool account can read them
 *
 * Steps 3-7 run in a single SSH session, so you only connect once.
 *
 * Usage: npm run deploy
 *
 * Requires Node 18+ and the OpenSSH client (ssh) plus tar on your PATH. Credentials are read from scripts/credentials.txt (copy scripts/credentials.example.txt). See https://wikitech.wikimedia.org/wiki/Help:Toolforge/Quickstart#Log_in_to_Toolforge
 */
/* eslint-disable n/no-process-exit, security/detect-non-literal-fs-filename */
'use strict';

const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { spawn, spawnSync } = require( 'child_process' );

class Deploy {
	constructor() {
		this.srcDir = path.resolve( __dirname, '..', 'src' );
		this.publicHtmlDir = path.join( this.srcDir, 'public_html' );
		this.credentialsPath = path.join( __dirname, 'credentials.txt' );
		this.sshEnv = process.env;
		this.askpass = null;
		this.keyCopyDir = null;
	}

	async execute() {
		const passphrase = await this.promptHidden( 'SSH key passphrase: ' );
		const creds = this.loadCredentials();
		const uploadList = this.getUploadList();
		this.checkForTestSettings();

		try {
			this.setupPassphrase( passphrase );
			this.secureKeyIfNeeded( creds );
			await this.deploy( creds, uploadList );
		} finally {
			if ( this.askpass ) {
				this.askpass.cleanup();
			}
			if ( this.keyCopyDir ) {
				fs.rmSync( this.keyCopyDir, { recursive: true, force: true } );
			}
		}
	}

	fail( message ) {
		console.error( `Error: ${ message }` );
		process.exit( 1 );
	}

	loadCredentials() {
		if ( !fs.existsSync( this.credentialsPath ) ) {
			this.fail( 'scripts/credentials.txt not found. Copy scripts/credentials.example.txt to scripts/credentials.txt and fill it in.' );
		}
		const creds = {};
		for ( const rawLine of fs.readFileSync( this.credentialsPath, 'utf8' ).split( /\r?\n/ ) ) {
			const line = rawLine.trim();
			if ( !line || line.startsWith( '#' ) ) {
				continue;
			}
			const eq = line.indexOf( '=' );
			if ( eq === -1 ) {
				continue;
			}
			creds[ line.slice( 0, eq ).trim() ] = line.slice( eq + 1 ).trim().replace( /^(["'])(.*)\1$/, '$2' );
		}
		for ( const key of [ 'TOOLFORGE_USERNAME', 'TOOLFORGE_SSH_KEY_PATH', 'TOOLFORGE_TOOL_NAME' ] ) {
			if ( !creds[ key ] ) {
				this.fail( `${ key } is missing from scripts/credentials.txt.` );
			}
		}
		creds.TOOLFORGE_SSH_KEY_PATH = creds.TOOLFORGE_SSH_KEY_PATH.replace( /^~(?=[\\/])/, os.homedir() );
		if ( !fs.existsSync( creds.TOOLFORGE_SSH_KEY_PATH ) ) {
			this.fail( `SSH key not found: ${ creds.TOOLFORGE_SSH_KEY_PATH }` );
		}
		// These values end up in a remote shell command, so keep them strict.
		if ( !/^[a-z0-9][a-z0-9-]*$/.test( creds.TOOLFORGE_TOOL_NAME ) ) {
			this.fail( 'TOOLFORGE_TOOL_NAME must contain only lowercase letters, digits and hyphens.' );
		}
		if ( !/^[a-z0-9][a-z0-9_-]*$/.test( creds.TOOLFORGE_USERNAME ) ) {
			this.fail( 'TOOLFORGE_USERNAME must contain only lowercase letters, digits, underscores and hyphens.' );
		}
		return creds;
	}

	// Returns the paths (relative to src/) to put in the tar archive: src/task-*.sh and src/public_html. Checks before anything on Toolforge is deleted that the gitignored files the bot needs are present.
	getUploadList() {
		const shFiles = fs.readdirSync( this.srcDir )
			.filter( ( name ) => /^task-.*\.sh$/.test( name ) && fs.statSync( path.join( this.srcDir, name ) ).isFile() )
			.sort();
		if ( !shFiles.length ) {
			this.fail( 'No src/task-*.sh files found. Copy each src/task-*.sh.example to src/task-*.sh and fill in the password.' );
		}
		if ( !fs.existsSync( this.publicHtmlDir ) ) {
			this.fail( `${ this.publicHtmlDir } does not exist.` );
		}
		const requiredFiles = [
			'public_html/Task1FGTC/config.php',
			'public_html/Task7RFACount/config.php',
			'public_html/TaskAPerms/config.php',
			'public_html/TaskBSuspiciousFiles/config.php'
		];
		const missing = requiredFiles.filter( ( file ) => !fs.existsSync( path.join( this.srcDir, file ) ) );
		if ( missing.length ) {
			this.fail( `These files are missing. Copy them from their .example files and fill them in:\n  src/${ missing.join( '\n  src/' ) }` );
		}
		const extraFiles = fs.existsSync( path.join( this.srcDir, '.lighttpd.conf' ) ) ? [ '.lighttpd.conf' ] : [];
		return [ ...shFiles, ...extraFiles, 'public_html' ];
	}

	// Removes PHP comments (// ..., # ..., /* ... */) so that commented-out settings are ignored. Leaves strings alone.
	stripPhpComments( code ) {
		let output = '';
		let quote = null;
		for ( let i = 0; i < code.length; i++ ) {
			const ch = code[ i ];
			if ( quote ) {
				output += ch;
				if ( ch === '\\' ) {
					output += code[ ++i ] || '';
				} else if ( ch === quote ) {
					quote = null;
				}
			} else if ( ch === '\'' || ch === '"' ) {
				quote = ch;
				output += ch;
			} else if ( code.startsWith( '/*', i ) ) {
				const end = code.indexOf( '*/', i + 2 );
				i = end === -1 ? code.length : end + 1;
			} else if ( code.startsWith( '//', i ) || ch === '#' ) {
				const end = code.indexOf( '\n', i );
				i = end === -1 ? code.length : end - 1;
			} else {
				output += ch;
			}
		}
		return output;
	}

	// Refuses to deploy a config.php that has test settings turned on. The hourly cron job would use them: $TEST_PAGES makes Task 1 ignore pings and work on the test pages instead, and $READ_ONLY_TEST_MODE = true stops the bot from making edits.
	checkForTestSettings() {
		const problems = [];
		for ( const taskDir of fs.readdirSync( this.publicHtmlDir ) ) {
			const configPath = path.join( this.publicHtmlDir, taskDir, 'config.php' );
			if ( !fs.existsSync( configPath ) ) {
				continue;
			}
			const relativePath = `src/public_html/${ taskDir }/config.php`;
			const code = this.stripPhpComments( fs.readFileSync( configPath, 'utf8' ) );

			// If a variable is set more than once, the last one wins, same as in PHP.
			const readOnlyValues = [ ...code.matchAll( /\$READ_ONLY_TEST_MODE\s*=\s*([^;]*);/g ) ];
			if ( readOnlyValues.length ) {
				const value = readOnlyValues[ readOnlyValues.length - 1 ][ 1 ].trim();
				if ( !/^(false|0)$/i.test( value ) ) {
					problems.push( `${ relativePath }: $READ_ONLY_TEST_MODE is ${ value }. Set it to false.` );
				}
			}

			const testPagesValues = [ ...code.matchAll( /\$TEST_PAGES\s*=\s*(?:\[([\s\S]*?)\]|array\s*\(([\s\S]*?)\))\s*;/gi ) ];
			if ( testPagesValues.length ) {
				const last = testPagesValues[ testPagesValues.length - 1 ];
				const contents = ( last[ 1 ] ?? last[ 2 ] ).replace( /[\s,]/g, '' );
				if ( contents ) {
					problems.push( `${ relativePath }: $TEST_PAGES is not empty. Empty it or comment out the pages.` );
				}
			} else if ( /\$TEST_PAGES\s*=/.test( code ) ) {
				problems.push( `${ relativePath }: could not read $TEST_PAGES. Set it to [] or a list of pages in square brackets.` );
			}
		}
		if ( problems.length ) {
			this.fail( `Test settings are turned on, so nothing was deployed:\n  ${ problems.join( '\n  ' ) }` );
		}
	}

	// Reads a line from the terminal without echoing it.
	promptHidden( question ) {
		return new Promise( ( resolve ) => {
			if ( !process.stdin.isTTY ) {
				this.fail( 'A passphrase is needed but there is no terminal to prompt on.' );
			}
			process.stdout.write( question );
			let input = '';
			process.stdin.setRawMode( true );
			process.stdin.resume();
			process.stdin.setEncoding( 'utf8' );
			const onData = ( chunk ) => {
				for ( const ch of chunk ) {
					if ( ch === '\r' || ch === '\n' || ch === '\u0004' ) {
						process.stdin.setRawMode( false );
						process.stdin.pause();
						process.stdin.removeListener( 'data', onData );
						process.stdout.write( '\n' );
						resolve( input );
						return;
					} else if ( ch === '\u0003' ) {
						process.stdout.write( '\n' );
						process.exit( 130 );
					} else if ( ch === '\u007f' || ch === '\b' ) {
						input = input.slice( 0, -1 );
					} else {
						input += ch;
					}
				}
			};
			process.stdin.on( 'data', onData );
		} );
	}

	// Creates a tiny executable that ssh uses (via SSH_ASKPASS) to obtain the passphrase non-interactively. The passphrase itself is only passed through an environment variable, never written to disk.
	makeAskpass() {
		const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'novembot-askpass-' ) );
		const isWindows = process.platform === 'win32';
		const file = path.join( dir, isWindows ? 'askpass.cmd' : 'askpass.sh' );
		const body = isWindows ?
			`@"${ process.execPath }" -p "process.env.NOVEMBOT_SSH_PASSPHRASE || ''"\r\n` :
			`#!/bin/sh\nexec "${ process.execPath }" -p 'process.env.NOVEMBOT_SSH_PASSPHRASE || ""'\n`;
		fs.writeFileSync( file, body, { mode: 0o700 } );
		return { file, cleanup: () => fs.rmSync( dir, { recursive: true, force: true } ) };
	}

	setupPassphrase( passphrase ) {
		this.askpass = this.makeAskpass();
		this.sshEnv = {
			...process.env,
			NOVEMBOT_SSH_PASSPHRASE: passphrase,
			SSH_ASKPASS: this.askpass.file,
			SSH_ASKPASS_REQUIRE: 'force',
			// Older OpenSSH only uses SSH_ASKPASS when DISPLAY is set
			DISPLAY: process.env.DISPLAY || 'novembot-deploy'
		};
	}

	// Windows OpenSSH refuses a key whose permissions are too open, and keys on a WSL share (\\wsl.localhost\...) always look too open. Use a temporary copy that only you can read.
	secureKeyIfNeeded( creds ) {
		if ( process.platform !== 'win32' || !creds.TOOLFORGE_SSH_KEY_PATH.startsWith( '\\\\' ) ) {
			return;
		}
		this.keyCopyDir = fs.mkdtempSync( path.join( os.tmpdir(), 'novembot-key-' ) );
		const copy = path.join( this.keyCopyDir, 'key' );
		fs.copyFileSync( creds.TOOLFORGE_SSH_KEY_PATH, copy );
		const user = `${ process.env.USERDOMAIN }\\${ process.env.USERNAME }`;
		for ( const aclArgs of [ [ copy, '/inheritance:r' ], [ copy, '/grant:r', `${ user }:(R,D)` ] ] ) {
			const result = spawnSync( 'icacls', aclArgs, { stdio: 'ignore' } );
			if ( result.status !== 0 ) {
				this.fail( 'Could not restrict permissions on the temporary copy of the SSH key.' );
			}
		}
		creds.TOOLFORGE_SSH_KEY_PATH = copy;
	}

	// Logs into Toolforge over SSH, becomes the tool account, and runs a command. Optionally feeds a stream (tar) to the remote command's stdin. remoteCommand must not contain single quotes, since it is wrapped in bash -c '...'.
	remote( creds, remoteCommand, stdinSource ) {
		if ( remoteCommand.includes( '\'' ) ) {
			this.fail( 'Internal error: remote command contains a single quote.' );
		}
		return new Promise( ( resolve, reject ) => {
			const sshArgs = [
				'-i', creds.TOOLFORGE_SSH_KEY_PATH,
				'-o', 'IdentitiesOnly=yes',
				'-o', 'StrictHostKeyChecking=accept-new',
				`${ creds.TOOLFORGE_USERNAME }@login.toolforge.org`,
				`become ${ creds.TOOLFORGE_TOOL_NAME } bash -c '${ remoteCommand }'`
			];
			console.log( `> ssh ${ sshArgs.join( ' ' ) }\n` );
			const ssh = spawn( 'ssh', sshArgs, { env: this.sshEnv, stdio: [ stdinSource ? 'pipe' : 'inherit', 'inherit', 'inherit' ] } );
			if ( stdinSource ) {
				stdinSource.pipe( ssh.stdin );
			}
			ssh.on( 'error', reject );
			ssh.on( 'close', ( code ) => code === 0 ? resolve() : reject( new Error( `ssh exited with code ${ code }` ) ) );
		} );
	}

	// Streams a tar archive of the given paths (relative to src/), so nothing containing passwords is written to disk.
	tar( uploadList ) {
		// bsdtar (Windows 10+) and GNU tar both support -C
		const tar = spawn( 'tar', [ '-C', this.srcDir, '-cf', '-', ...uploadList ], { stdio: [ 'ignore', 'pipe', 'inherit' ] } );
		tar.on( 'error', ( e ) => this.fail( `Could not run tar: ${ e.message }` ) );
		tar.on( 'close', ( code ) => {
			if ( code !== 0 ) {
				this.fail( `tar exited with code ${ code }. Nothing was extracted, but files on Toolforge may already have been deleted. Fix the problem and run the deploy again.` );
			}
		} );
		return tar.stdout;
	}

	async deploy( creds, uploadList ) {
		// Joined with && so that the first failing step stops the rest.
		const steps = [
			'cd ~',
			// Delete
			'rm -f error.log',
			'find . -maxdepth 1 -type f -name "task-*.*" -delete',
			'mkdir -p public_html',
			'find public_html -mindepth 1 -delete',
			// Upload. --warning=no-unknown-keyword silences GNU tar complaining about headers written by Windows bsdtar.
			'tar -xf - --no-same-owner --warning=no-unknown-keyword',
			// Strip Windows line endings from the bash files, in case an editor added them. A \r would end up in the password.
			'sed -i "s/\\r\\$//" task-*.sh',
			// Hide passwords: 0600 for password files, 0700 for bash files
			'find public_html -type f -name config.php -exec chmod 0600 {} +',
			'find . -maxdepth 1 -type f -name "*.sh" -exec chmod 0700 {} +',
			'find public_html -type f -name "*.sh" -exec chmod 0700 {} +',
			// Show the result
			'ls -la ~',
			'ls -laR ~/public_html'
		];
		console.log( `Uploading: src/${ uploadList.join( ', src/' ) }` );
		await this.remote( creds, steps.join( ' && ' ), this.tar( uploadList ) );

		console.log( `\nDeploy complete. Check the permissions above: config.php should be -rw------- and the .sh files -rwx------.\nIf src/.lighttpd.conf changed, restart the webservice so it takes effect: toolforge webservice php8.4 restart\nhttps://${ creds.TOOLFORGE_TOOL_NAME }.toolforge.org/` );
	}
}

module.exports = Deploy;
module.exports.Deploy = Deploy;

if ( require.main === module ) {
	const deploy = new Deploy();
	deploy.execute().catch( ( e ) => deploy.fail( e.message ) );
}
