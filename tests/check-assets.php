<?php

/**
 * Checks that the files this package names are in it: the folders and files of the build aliases, the folders that
 * package.json fills, and the entry file of every library that is part of the package. Where bin/prepare_release_files.sh
 * removes the entry file on purpose, the library must have a minified file instead.
 *
 * Usage: php tests/check-assets.php
 *
 * @copyright Copyright (C) 1998 - 2026 7x. All rights reserved.
 * @license GNU General Public License v2.0 or any later version
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$vendors = 'src/bundle/Resources/public/vendors';
$errors = [];
$checked = 0;

$check = static function (string $path, string $namedBy) use ($root, &$errors, &$checked): void {
    ++$checked;
    $full = $root . '/' . $path;
    if (is_dir($full) ? count((array)scandir($full)) <= 2 : !is_file($full) || filesize($full) === 0) {
        $errors[] = sprintf('%s, named by %s, is missing or empty', $path, $namedBy);
    }
};

// The aliases other packages build with
$setup = 'src/bundle/Resources/encore/ibexa.config.setup.js';
preg_match_all(
    '~path\.resolve\(\'\./vendor/se7enxweb/admin-ui-assets/([^\']+)\'\)~',
    (string)file_get_contents($root . '/' . $setup),
    $aliases
);
foreach ($aliases[1] as $path) {
    $check($path, $setup);
}
if ($aliases[1] === []) {
    $errors[] = $setup . ' names no files';
}

// The folders and files filled by the steps of package.json
$scripts = json_decode((string)file_get_contents($root . '/package.json'), true, 512, JSON_THROW_ON_ERROR)['scripts'];
$steps = 0;
foreach ($scripts as $name => $command) {
    if (strpos($name, 'move-') === 0 && preg_match('~(?:cp -r|cp|mv) \S+ (src/bundle/Resources/\S+?);?(?:\s|$)~', $command, $target)) {
        ++$steps;
        $check($target[1], 'the step ' . $name . ' of package.json');
    }
}
if ($steps === 0) {
    $errors[] = 'package.json has no step that copies a library';
}

// The files the release script removes on purpose
$script = (string)file_get_contents($root . '/bin/prepare_release_files.sh');
$variables = [];
preg_match_all('~^(\w+)="([^"]*)"$~m', $script, $assignments, PREG_SET_ORDER);
foreach ($assignments as [, $name, $value]) {
    $variables['$' . $name] = strtr($value, $variables);
}
krsort($variables);
$removed = [];
preg_match_all('~^rm -r (.+)$~m', $script, $commands);
foreach ($commands[1] as $command) {
    foreach (preg_split('~\s+~', trim($command)) ?: [] as $path) {
        $removed[] = strtr(str_replace('"', '', $path), $variables);
    }
}
$isRemoved = static function (string $path) use ($removed): bool {
    foreach ($removed as $entry) {
        if ($path === $entry || strpos($path, rtrim($entry, '/') . '/') === 0) {
            return true;
        }
    }

    return false;
};

// The entry file of every library
$libraries = array_merge(
    (array)glob($root . '/' . $vendors . '/*/package.json'),
    (array)glob($root . '/' . $vendors . '/@*/*/package.json')
);
foreach ($libraries as $file) {
    $library = substr(dirname((string)$file), strlen($root) + 1);
    $main = json_decode((string)file_get_contents((string)$file), true, 512, JSON_THROW_ON_ERROR)['main'] ?? '';
    if ($main === '') {
        continue;
    }
    $candidates = array_filter(
        [$main, $main . '.js', rtrim($main, '/') . '/index.js'],
        static function (string $path) use ($root, $library): bool {
            return is_file($root . '/' . $library . '/' . $path);
        }
    );
    ++$checked;
    $entry = $library . '/' . preg_replace('~^\./~', '', $main);
    if ($candidates === [] && $isRemoved($entry)) {
        $minified = array_merge(
            (array)glob($root . '/' . $library . '/*/*.min.js'),
            (array)glob($root . '/' . $library . '/*/*/*.min.js')
        );
        if ($minified === []) {
            $errors[] = sprintf('%s has neither its entry file nor a minified file', $library);
        }
    } elseif ($candidates === []) {
        $errors[] = sprintf('%s/%s, the entry file of the library, is missing', $library, $main);
    }
}

foreach ($errors as $error) {
    echo 'FAIL ', $error, PHP_EOL;
}
printf(
    '%s: %d named files and folders checked, %d of them entry files of libraries, %d errors' . PHP_EOL,
    $errors === [] ? 'OK' : 'FAILED',
    $checked,
    $checked - count($aliases[1]) - $steps,
    count($errors)
);
exit($errors === [] ? 0 : 1);
