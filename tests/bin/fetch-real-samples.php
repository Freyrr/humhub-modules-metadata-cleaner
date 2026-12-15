<?php

/**
 * @license AGPL-3.0-or-later
 *
 * Downloads the real-world samples listed in
 * tests/codeception/_data/real-world/manifest.json: photos, videos and audio
 * files from real cameras and phones, with their metadata untouched. They
 * are used by RealWorldSamplesTest and are not part of the repository.
 *
 *   php tests/bin/fetch-real-samples.php            download what is missing and check it
 *   php tests/bin/fetch-real-samples.php --update   also write the checksums of new entries
 *
 * Every file is checked against the SHA-256 in the manifest; a file that
 * does not match is deleted and the script fails.
 */

$root = dirname(__DIR__) . '/codeception/_data/real-world';
$manifestPath = $root . '/manifest.json';
$dir = $root . '/files';
$update = in_array('--update', $argv, true);

$manifest = json_decode((string)file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
    fwrite(STDERR, "Cannot create $dir\n");
    exit(1);
}

$base = 'https://raw.githubusercontent.com/drewnoakes/metadata-extractor-images/' . $manifest['commit'] . '/';
$context = stream_context_create(['http' => ['timeout' => 120, 'user_agent' => 'metadata-cleaner-tests']]);
$failed = 0;
$changed = false;

foreach ($manifest['files'] as $i => $entry) {
    $name = $entry['name'];
    if (!preg_match('/^[a-z0-9][a-z0-9.-]*$/', $name)) {
        fwrite(STDERR, "Bad local name: $name\n");
        exit(1);
    }
    $target = $dir . '/' . $name;
    $expected = $entry['sha256'] ?? null;

    if (is_file($target) && $expected !== null && hash_file('sha256', $target) === $expected) {
        echo "ok      $name\n";
        continue;
    }
    if ($expected === null && !$update) {
        fwrite(STDERR, "no hash $name (run with --update)\n");
        $failed++;
        continue;
    }

    $url = $base . implode('/', array_map('rawurlencode', explode('/', $entry['path'])));
    $data = @file_get_contents($url, false, $context);
    if ($data === false) {
        fwrite(STDERR, "FAILED  $name: cannot download $url\n");
        $failed++;
        continue;
    }
    $hash = hash('sha256', $data);
    if ($expected === null) {
        $manifest['files'][$i]['sha256'] = $hash;
        $manifest['files'][$i]['size'] = strlen($data);
        $changed = true;
    } elseif ($hash !== $expected) {
        @unlink($target);
        fwrite(STDERR, "FAILED  $name: checksum mismatch\n");
        $failed++;
        continue;
    }
    file_put_contents($target, $data);
    echo "fetched $name (" . strlen($data) . " bytes)\n";
}

if ($changed) {
    file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    echo "Manifest updated.\n";
}

exit($failed > 0 ? 1 : 0);
