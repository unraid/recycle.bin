#!/usr/bin/php
<?php
/* Runs configure_recycle_bin in a temp directory and checks that the repository path never gets an
 * empty component, which makes smbd panic.  Usage: php tests/repository_path_test.php
 */
$root	= dirname(__DIR__);
$script	= file_get_contents("$root/source/scripts/configure_recycle_bin");
$page	= file_get_contents("$root/source/RecycleBinSettings.page");

/* Stop if a live path can no longer be redirected, so a test run cannot touch a server's Samba configuration. */
$live_paths = array("/etc/samba/smb-shares.conf", "/var/run/recycle.bin.pid", '"/tmp/"', "'/usr/local/emhttp'");
foreach ($live_paths as $path) {
	if (strpos($script, $path) === false) {
		echo "FAIL $path is not in configure_recycle_bin, update this test before running it\n";
		exit(1);
	}
}

function repository($script, $parameters) {
	global $live_paths;
	/* Only write inside a new private directory, so nobody else can plant a symlink in it. */
	$tmp = sys_get_temp_dir()."/recycle.bin.test.".bin2hex(random_bytes(16));
	foreach (array("", "/webGui", "/webGui/include", "/share", "/share/.Recycle.Bin", "/recycle.bin") as $d) {
		if (!mkdir($tmp.$d, 0700)) {
			echo "FAIL could not create $tmp$d\n";
			exit(1);
		}
	}
	$cfg	= var_export(array("PARAMETERS" => $parameters, "INCLUDE_UD" => "no"), true);
	$files	= array(
		"/webGui/include/Wrappers.php"	=> "<?php function parse_plugin_cfg(\$p, \$s=false) { return $cfg; }",
		"/smb.conf"						=> "[Storage]\n\tpath = $tmp/share\n",
		"/pid"							=> "",
		"/run.php"						=> str_replace(
			$live_paths,
			array("$tmp/smb.conf", "$tmp/pid", "\"$tmp/\"", "'$tmp'"), $script));
	foreach ($files as $name => $content) {
		file_put_contents($tmp.$name, $content);
	}
	exec("cd ".escapeshellarg($tmp)." && ".escapeshellarg(PHP_BINARY)." -d error_reporting=0 run.php 2>&1", $output, $rc);
	preg_match('/recycle:repository = (.*)/', file_get_contents("$tmp/smb.conf"), $m);

	foreach (array_merge(array_keys($files), array("/recycle.bin/recycle_bins")) as $name) {
		@unlink($tmp.$name);
	}
	foreach (array("/recycle.bin", "/share/.Recycle.Bin", "/share", "/webGui/include", "/webGui", "") as $d) {
		@rmdir($tmp.$d);
	}
	return ($rc === 0 && isset($m[1])) ? $m[1] : null;
}

/* Expand like vfs_recycle does, including trimming slashes from the end. */
function expand($repository, $machine) {
	return rtrim(strtr($repository, array('%P' => '/mnt/user/Storage', '%S' => 'Storage', '%u' => 'bob', '%m' => $machine)), '/');
}

$failed = 0;
function check($name, $ok, $detail) {
	global $failed;
	echo ($ok ? "ok   " : "FAIL ")."$name => $detail\n";
	$failed += $ok ? 0 : 1;
}

/* Layouts and their expected expansion for a client that sends a machine name. */
$layouts = array(
	''			=> '.Recycle.Bin',
	'%P'		=> '.Recycle.Bin/mnt/user/Storage',
	'/%P'		=> '.Recycle.Bin/mnt/user/Storage',
	' %P'		=> '.Recycle.Bin/mnt/user/Storage',
	'%m/%P'		=> '.Recycle.Bin/pc/mnt/user/Storage',
	'%P/%S'		=> '.Recycle.Bin/mnt/user/Storage/Storage',
	'%u/%P/%m'	=> '.Recycle.Bin/bob/mnt/user/Storage/pc',
	'%m/%S'		=> '.Recycle.Bin/pc/Storage',
	'%S/%m'		=> '.Recycle.Bin/Storage/pc',
);
foreach ($layouts as $parameters => $expected) {
	$repository	= repository($script, $parameters);
	$path		= $repository === null ? "script failed" : expand($repository, 'pc');
	check("[$parameters]", $path === $expected, $path);
}

/* The examples in the settings help have to be safe for clients that send no machine name. */
preg_match_all("/(?:For example|, eg) '(%[^']+)'/", $page, $m);
check("help has examples", count($m[1]) > 0, count($m[1])." found");
foreach (array_unique($m[1]) as $parameters) {
	$repository	= repository($script, $parameters);
	$path		= $repository === null ? "script failed" : expand($repository, '');
	check("help example [$parameters], no machine name", $repository !== null && strpos($path, '//') === false, $path);
}

exit($failed ? 1 : 0);
