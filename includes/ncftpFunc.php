<?php
// --- includes/ncftpFunc.php --- ver 5.1.1 --- 2026-12-24 ---
// LICENSE
//
// This program is free software. You can redistribute it and / or
// modify it under the terms of the GNU General Public License (GPL)
// which is published by The Free Software Foundation; either in version 2
// of this license or later version of your choice.
// However, respect the following:
//
// It is forbidden to use this program in competition with Saldi.DK ApS
// or other proprietor of the program without prior written agreement.
//
// The program is published with the hope that it will be beneficial,
// but WITHOUT ANY KIND OF CLAIM OR WARRANTY. See
// GNU General Public License for more details.
//
// Copyright (c) 2026-2026 Danosoft ApS
// ----------------------------------------------------------------------
// 20261130 CL/MMR SST-1052 New file. ncftpRun() runs ncftp with the stored FTP settings without a shell, and ftpValueIsSafe() refuses values that would add lines to the ncftp commands.
//                 ncftpCanRun() lets a caller check the values before it moves local files; ftpCommandValueIsSafe() also refuses ";" in folder and file names.
//                 ncftpPutVerified() uploads a file and checks it by downloading it again into a fresh folder.
// 20261203 CL/MMR SST-1052 ncftpCanRun() and ncftpRun() write one line to the PHP error log when ncftp is not started (a refused value, or proc_open() not available), without the values.
// 20261224 CL/MMR SST-1099 ncftp goes on after a cd that fails and still exits with 0, so a file could land in, and be checked in, the wrong folder.
//                 ncftpPutVerified() now sends the folder path in the put and the get instead of cd lines (ncftpFolderCommands()), so a folder that cannot be opened makes the upload fail.
//                 New ncftpGetFile() fetches a file the same way into a fresh folder; neither an older nor a broken download (an error line from ncftp for the get) counts as the file.

if (!function_exists('ftpValueIsSafe')) {
	/**
	 * Tells whether a stored FTP value (server, user, password, folder, file name) may be used in an ncftp call.
	 * ncftp reads its commands one per line, so control characters such as line breaks are refused.
	 *
	 * @param mixed $value
	 * @return bool
	 */
	function ftpValueIsSafe($value) {
		return !preg_match('/[\x00-\x1F\x7F]/', (string)$value);
	}
}

if (!function_exists('ftpCommandValueIsSafe')) {
	/**
	 * Tells whether a value may be part of an ncftp command line (a folder or file name): it holds no control
	 * character and no ";", which ncftp's command parser reads as the end of a command. Nothing else is checked;
	 * how ncftp reads other characters (for example quotes) is unchanged from the old command files.
	 *
	 * @param mixed $value
	 * @return bool
	 */
	function ftpCommandValueIsSafe($value) {
		return ftpValueIsSafe($value) && strpos((string) $value, ';') === false;
	}
}

if (!function_exists('ncftpCanRun')) {
	/**
	 * Tells whether ncftpRun() would start ncftp with these values, so a caller can check before it moves local files.
	 * Server, user and password travel in the URL argument and only need to be free of control characters.
	 * Each command line is read by ncftp's own command parser, which ends a command at ";", so a command line
	 * must pass ftpCommandValueIsSafe().
	 *
	 * @param mixed $host
	 * @param mixed $user
	 * @param mixed $pass
	 * @param mixed $commands
	 * @return bool
	 */
	function ncftpCanRun($host, $user, $pass, $commands) {
		if (!is_array($commands)) {
			return false;
		}
		foreach (array_merge(array($host, $user, $pass), $commands) as $value) {
			if (!ftpValueIsSafe($value)) {
				error_log('ncftp not started: a stored FTP value (server, user, password, folder or file name) contains a control character');
				return false;
			}
		}
		foreach ($commands as $command) {
			if (!ftpCommandValueIsSafe($command)) {
				error_log('ncftp not started: a stored FTP folder or file name contains ";"');
				return false;
			}
		}
		return true;
	}
}

if (!function_exists('ncftpRun')) {
	/**
	 * Runs ncftp against ftp://<user>:<password>@<server> and feeds it the given commands.
	 * The program is started directly (no shell), so the stored values are passed as one argument
	 * and cannot start other commands. Nothing runs when a value contains a control character.
	 *
	 * @param string   $host      Server, as stored (box1 / oiourl).
	 * @param string   $user      User name, as stored.
	 * @param string   $pass      Password, as stored.
	 * @param string[] $commands  ncftp commands, one per entry, e.g. ['cd bilag', 'get bilag_12', 'bye'].
	 * @param string   $workDir   Local folder ncftp runs in; put and get use files relative to it.
	 * @param string   $logFile   File that receives ncftp's output, relative to $workDir or absolute.
	 * @param bool     $appendLog Append to $logFile instead of overwriting it.
	 * @return bool True when ncftp ran and exited with status 0; false (nothing run) when $commands is not an array.
	 */
	function ncftpRun($host, $user, $pass, $commands, $workDir, $logFile, $appendLog = false) {
		global $exec_path;

		if (!ncftpCanRun($host, $user, $pass, $commands)) {
			return false;
		}
		if (!function_exists('proc_open')) {
			error_log('ncftp not started: proc_open() is not available (check disable_functions)');
			return false;
		}
		if (!is_dir($workDir)) {
			return false;
		}
		if (substr($logFile, 0, 1) !== '/') {
			$logFile = rtrim($workDir, '/') . '/' . $logFile;
		}
		$url = 'ftp://' . $user . ':' . $pass . '@' . $host;
		$descriptors = array(
			0 => array('pipe', 'r'),
			1 => array('file', $logFile, $appendLog ? 'a' : 'w'),
		);
		// Same default as includes/settings.php.
		$binDir = (isset($exec_path) && $exec_path !== '') ? $exec_path : '/usr/bin';
		$process = proc_open(array($binDir . '/ncftp', $url), $descriptors, $pipes, $workDir);
		if (!is_resource($process)) {
			return false;
		}
		fwrite($pipes[0], implode("\n", $commands) . "\n");
		fclose($pipes[0]);
		return proc_close($process) === 0;
	}
}

if (!function_exists('ncftpFolderCommands')) {
	/**
	 * Turns folder commands such as ['mkdir bilag', 'cd bilag', 'mkdir kladde_7', 'cd kladde_7'] into commands that do
	 * not change folder, ['mkdir bilag', 'mkdir bilag/kladde_7'], plus the folder the cd lines lead to, 'bilag/kladde_7'.
	 * ncftp reports a cd that fails, goes on in the folder it was in and still exits with 0, so a put or get after a
	 * failed cd works on the wrong folder (SST-1099). With the folder in the put and get themselves, a folder that
	 * cannot be opened makes the transfer fail instead.
	 * A mkdir after a cd gets the folder in front of its name; other commands are kept as they are. A cd with nothing
	 * after it is left out (ncftp only prints its usage for it).
	 *
	 * @param mixed $commands
	 * @return array{0: string[], 1: string}|false The commands without cd lines and the folder ('' for the login
	 *         folder); false when $commands is not a list, or a cd folder holds a space, a quote, a backslash or one of
	 *         * ? [ ], which ncftp reads as more than one name or as a pattern (a cd like that never opened the folder).
	 */
	function ncftpFolderCommands($commands) {
		if (!is_array($commands)) {
			return false;
		}
		$kept = array();
		$folder = '';
		foreach ($commands as $command) {
			$command = (string) $command;
			if (preg_match('/^cd(?:\s+(.*))?$/s', $command, $match)) {
				$name = isset($match[1]) ? rtrim($match[1]) : '';
				if ($name === '') {
					continue;
				}
				if (preg_match('/[\s"\'\\\\*?\[\]]/', $name)) {
					return false;
				}
				if (substr($name, 0, 1) === '/') {
					$folder = rtrim($name, '/');
					$folder = ($folder === '') ? '/' : $folder;
				} else {
					$folder = ncftpRemotePath($folder, rtrim($name, '/'));
				}
			} elseif ($folder !== '' && preg_match('/^mkdir\s+(\S.*)$/s', $command, $match)) {
				$kept[] = 'mkdir ' . ncftpRemotePath($folder, $match[1]);
			} else {
				$kept[] = $command;
			}
		}
		return array($kept, $folder);
	}
}

if (!function_exists('ncftpRemotePath')) {
	/**
	 * Puts a folder from ncftpFolderCommands() in front of a name: ('bilag/kladde_7', 'bilag_12') gives
	 * 'bilag/kladde_7/bilag_12', ('', 'bilag_12') gives 'bilag_12' and ('/', 'x') gives '/x'.
	 *
	 * @param string $folder
	 * @param string $name
	 * @return string
	 */
	function ncftpRemotePath($folder, $name) {
		if ($folder === '') {
			return $name;
		}
		return ($folder === '/') ? '/' . $name : $folder . '/' . $name;
	}
}

if (!function_exists('ncftpGetFile')) {
	/**
	 * Fetches $remoteName from the folder that $dirCommands lead to (e.g. ['cd bilag', 'cd kladde_7']) into
	 * $workDir/$remoteName. The folder is part of the get (ncftpFolderCommands()), so a folder that cannot be opened
	 * fetches nothing (SST-1099). A file left at $workDir/$remoteName by an earlier request is removed first, and when
	 * it cannot be removed nothing is fetched. The file is fetched into a fresh folder and only moved into place when
	 * ncftp exited with 0, the file is there and ncftp reported no error for the get, so neither an older nor a broken
	 * download can count as this one. ncftp exits with 0 also when the server breaks off the transfer (426) and keeps
	 * the part it got; it then writes «get <path>: could not retrieve remote file.» (or «get <path>: server said: ...»)
	 * to its output, which is what is checked.
	 *
	 * @param string   $host
	 * @param string   $user
	 * @param string   $pass
	 * @param string[] $dirCommands commands before the get, e.g. ['cd bilag', 'cd kladde_7']
	 * @param string   $workDir     local folder the file is fetched into
	 * @param string   $remoteName  file name on the server, without a folder
	 * @param string   $logFile     ncftp log, relative to $workDir or absolute
	 * @return bool True when this call placed the fetched file at $workDir/$remoteName.
	 */
	function ncftpGetFile($host, $user, $pass, $dirCommands, $workDir, $remoteName, $logFile) {
		if (!ncftpCanRun($host, $user, $pass, $dirCommands)) {
			return false;
		}
		$folderCommands = ncftpFolderCommands($dirCommands);
		if ($folderCommands === false || $remoteName === '' || strpos((string) $remoteName, '/') !== false || !is_dir($workDir)) {
			return false;
		}
		list($commands, $folder) = $folderCommands;
		$commands[] = 'get ' . ncftpRemotePath($folder, $remoteName);
		$commands[] = 'bye';
		if (!ncftpCanRun($host, $user, $pass, $commands)) {
			return false;
		}
		$base = realpath($workDir);
		$target = "$base/$remoteName";
		// The fresh folder and the move need a writable folder; an older file there must go before anything is fetched.
		if ($base === false || !is_writable($base) || (is_dir($target) && !is_link($target))) {
			return false;
		}
		if ((file_exists($target) || is_link($target)) && !unlink($target)) {
			return false;
		}
		if (substr($logFile, 0, 1) !== '/') {
			$logFile = "$base/$logFile";
		}
		$stage = $base . '/ftpget_' . bin2hex(random_bytes(8));
		// The get's own output goes to a file of its own next to the fresh folder and is then written to $logFile.
		$getLog = "$stage.log";
		$ok = mkdir($stage, 0700) && ncftpRun($host, $user, $pass, $commands, $stage, $getLog);
		$output = is_file($getLog) ? (string) file_get_contents($getLog) : '';
		if (is_file($getLog)) {
			file_put_contents($logFile, $output);
			unlink($getLog);
		}
		$ok = $ok && !preg_match('/^get\s/m', $output)
			&& is_file("$stage/$remoteName")
			&& rename("$stage/$remoteName", $target);
		if (is_dir($stage)) {
			foreach (scandir($stage) as $entry) {
				if ($entry !== '.' && $entry !== '..' && is_file("$stage/$entry")) {
					unlink("$stage/$entry");
				}
			}
			rmdir($stage);
		}
		return $ok;
	}
}

if (!function_exists('ncftpPutVerified')) {
	/**
	 * Uploads $workDir/$localName to the FTP server as $remoteName and checks it by downloading it again.
	 * The file is copied into a fresh folder for the upload and downloaded into another fresh folder, so neither a file
	 * left from an earlier request nor a failed step can count as success. $workDir/$localName itself is never moved or
	 * removed here. Only when the put worked, the get worked and the copy is identical to the original is the checked
	 * copy placed at $workDir/$remoteName (where the old shell sequence left it) and true returned.
	 * The cd lines in $putDirCommands and $getDirCommands are not sent: the folder they lead to is put in front of the
	 * name in the put and the get (ncftpFolderCommands()), so a folder that cannot be opened makes the upload fail
	 * instead of placing the file, and finding it again, wherever ncftp stood (SST-1099).
	 *
	 * @param string   $host
	 * @param string   $user
	 * @param string   $pass
	 * @param string[] $putDirCommands commands before the put, e.g. ['mkdir bilag', 'cd bilag', 'mkdir kladde_7', 'cd kladde_7']
	 * @param string[] $getDirCommands commands before the get, e.g. ['cd bilag', 'cd kladde_7']
	 * @param string   $workDir        local folder that holds $localName (and the ncftp log)
	 * @param string   $localName      file to upload, in $workDir
	 * @param string   $remoteName     name on the server
	 * @param string   $logFile        ncftp log, relative to $workDir; the put overwrites it, the get appends
	 * @return bool
	 */
	function ncftpPutVerified($host, $user, $pass, $putDirCommands, $getDirCommands, $workDir, $localName, $remoteName, $logFile) {
		if (!ncftpCanRun($host, $user, $pass, $putDirCommands) || !ncftpCanRun($host, $user, $pass, $getDirCommands)) {
			return false;
		}
		$putFolder = ncftpFolderCommands($putDirCommands);
		$getFolder = ncftpFolderCommands($getDirCommands);
		if ($putFolder === false || $getFolder === false) {
			return false;
		}
		// Without a folder the put is sent as before; with one, put -z names the file on the server with its folder.
		$putCommands = array_merge($putFolder[0], array(($putFolder[1] === '') ? "put $remoteName" : "put -z $remoteName " . ncftpRemotePath($putFolder[1], $remoteName), 'bye'));
		$getCommands = array_merge($getFolder[0], array('get ' . ncftpRemotePath($getFolder[1], $remoteName), 'bye'));
		$source = rtrim($workDir, '/') . '/' . $localName;
		if (!ncftpCanRun($host, $user, $pass, $putCommands) || !ncftpCanRun($host, $user, $pass, $getCommands)
			|| $remoteName === '' || strpos($remoteName, '/') !== false || !is_file($source) || !is_dir($workDir)) {
			return false;
		}
		$base = realpath($workDir);
		// Checked before anything is sent: the checked copy could not be placed there.
		if (file_exists("$base/$remoteName") && !is_file("$base/$remoteName")) {
			return false;
		}
		$stage = $base . '/ftpput_' . bin2hex(random_bytes(8));
		$check = $stage . '_get';
		$ok = mkdir($stage, 0700) && mkdir($check, 0700) && copy($source, "$stage/$remoteName")
			&& ncftpRun($host, $user, $pass, $putCommands, $stage, "$base/$logFile")
			&& ncftpRun($host, $user, $pass, $getCommands, $check, "$base/$logFile", true)
			&& is_file("$check/$remoteName") && sha1_file("$check/$remoteName") === sha1_file($source);
		if ($ok) {
			$ok = rename("$check/$remoteName", "$base/$remoteName");
		}
		foreach (array($stage, $check) as $dir) {
			if (is_dir($dir)) {
				foreach (scandir($dir) as $entry) {
					if ($entry !== '.' && $entry !== '..' && is_file("$dir/$entry")) {
						unlink("$dir/$entry");
					}
				}
				rmdir($dir);
			}
		}
		return $ok;
	}
}
