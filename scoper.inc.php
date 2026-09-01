<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 *
 */

use Isolated\Symfony\Component\Finder\Finder;

$dependenciesToPrefix = json_decode(getenv('MATOMO_DEPENDENCIES_TO_PREFIX'), true);
$namespacesToPrefix = json_decode(getenv('MATOMO_NAMESPACES_TO_PREFIX'), true);
$isRenamingReferences = getenv('MATOMO_RENAME_REFERENCES') == 1;
$pluginName = getenv('MATOMO_PLUGIN');

$namespacesToExclude = [];
$forceNoGlobalAlias = false;

if ($isRenamingReferences) {
    $finders = [
        Finder::create()
            ->files()
            ->in(__DIR__)
            ->exclude('vendor')
            ->notName(['scoper.inc.php'])
            ->filter(function (\SplFileInfo $file) {
                return !($file->isLink() && $file->isDir());
            })
            ->filter(function (\SplFileInfo $file) {
                return !($file->isLink() && !$file->getRealPath());
            }),
    ];
} else {
    $finders = array_map(function ($dependency) {
        return Finder::create()
            ->files()
            ->in($dependency)
            // Unloadable once the patcher below drops its require, and it fails to parse before PHP 8.5.
            ->filter(function (\SplFileInfo $file) {
                return !str_ends_with(str_replace('\\', '/', $file->getPathname()), 'symfony/polyfill-uuid/bootstrap85.php');
            });
    }, $dependenciesToPrefix);
}

$namespacesToIncludeRegexes = array_map(function ($n) {
    $n = rtrim($n, '\\');
    return '/^' . preg_quote($n) . '(?:\\\\|$)/';
}, $namespacesToPrefix);

return [
    'expose-global-constants' => false,
    'expose-global-classes' => false,
    'expose-global-functions' => false,
    'force-no-global-alias' => $forceNoGlobalAlias,
    'prefix' => 'Matomo\\Dependencies\\' . $pluginName,
    'finders' => $finders,
    'patchers' => [
        // polyfill-uuid's bootstrap85.php declares global UUID_TYPE_* constants unguarded (collides with other
        // copies on PHP >= 8.5) and php-scoper cannot parse it. Drop its require; bootstrap80.php defines both
        // behind \defined() guards. Remove once upstream guards them or php-scoper parses the file.
        static function (string $filePath, string $prefix, string $contents): string {
            if (!str_ends_with(str_replace('\\', '/', $filePath), 'symfony/polyfill-uuid/bootstrap80.php')) {
                return $contents;
            }

            $patched = preg_replace(
                '/^if \(\\\\PHP_VERSION_ID >= 80500\) \{\s*require __DIR__ \. \'\/bootstrap85\.php\';\s*\}\n/m',
                '',
                $contents,
                -1,
                $count,
            );
            if ($patched === null || $count !== 1) {
                throw new \RuntimeException('polyfill-uuid bootstrap80.php no longer matches the patch in scoper.inc.php; review it.');
            }

            return $patched;
        },
    ],
    'include-namespaces' => $namespacesToIncludeRegexes,
    'exclude-namespaces' => $namespacesToExclude,
    'exclude-constants' => [
        'PIWIK_TEST_MODE',
        '/^self::/', // work around php-scoper bug
    ],
    'exclude-functions' => [
        'Piwik_ShouldPrintBackTraceWithMessage',
        // symfony/deprecation-contracts' global function: left unprefixed so scoped calls resolve to core's
        // copy, since the plugin loads vendor/autoload.php, not the alias php-scoper writes to scoper-autoload.php.
        'trigger_deprecation',
    ],
];
