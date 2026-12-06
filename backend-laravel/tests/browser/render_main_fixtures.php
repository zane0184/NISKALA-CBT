<?php
/**
 * Compile selected production Blade templates and emit static markup fixtures.
 * PHP expressions/directives are deliberately not executed; their surrounding
 * HTML is retained to inspect source-derived layout and controls without Laravel,
 * database access, or HTTP. These fixtures are not functional application pages.
 */
require dirname(__DIR__, 2).'/vendor/autoload.php';

use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;

Container::setInstance(new Container());
$root = dirname(__DIR__, 2);
$compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir().'/cbt-main-blade-cache');
$out = __DIR__.'/.artifacts/main';
if (!is_dir($out) && !mkdir($out, 0775, true) && !is_dir($out)) {
    throw new RuntimeException('Cannot create main fixture directory');
}

$views = [
    'login' => 'resources/views/auth/login.blade.php',
    'admin-dashboard' => 'resources/views/livewire/admin/dashboard.blade.php',
    'admin-users' => 'resources/views/livewire/admin/user-management.blade.php',
    'teacher-dashboard' => 'resources/views/livewire/teacher/portal-dashboard.blade.php',
    'student-exams' => 'resources/views/student/exams/index.blade.php',
    'student-exam-runner' => 'resources/views/student/exams/show.blade.php',
];
$cssPath = realpath($root.'/public/css/student-portal.css');
$cssText = $cssPath ? file_get_contents($cssPath) : '';
$cssTag = $cssText !== false && $cssText !== '' ? '<style data-fixture-source="public/css/student-portal.css">'.$cssText.'</style>' : '';

foreach ($views as $name => $relative) {
    $path = $root.'/'.$relative;
    $source = file_get_contents($path);
    if ($source === false) throw new RuntimeException('Cannot read '.$relative);
    $compiled = $compiler->compileString($source);

    // Keep authored HTML and CSS but do not execute PHP or dynamic application JS.
    $markup = preg_replace('/<\?php.*?\?>/s', '', $compiled);
    $markup = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $markup);
    $markup = preg_replace('/<link\b([^>]*?)href=""([^>]*)>/i', '<link$1$2>', $markup);

    if (in_array($name, ['admin-dashboard', 'admin-users', 'teacher-dashboard'], true)) {
        $navLabel = $name === 'admin-dashboard' ? 'Dashboard Admin Madrasah' : ($name === 'admin-users' ? 'Manajemen Pengguna' : 'Dashboard Guru');
        $navHref = $name === 'teacher-dashboard' ? '/guru/dashboard' : ($name === 'admin-users' ? '/admin/users' : '/admin/dashboard');
        $markup = '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$navLabel.' - Fixture</title>'.$cssTag.'<style>body{margin:0;background:#f1f5f9;font-family:system-ui,sans-serif;color:#172b25}.fixture-shell{max-width:1280px;margin:auto;padding:1rem}.fixture-nav{display:flex;gap:1rem;padding:1rem;background:#102f29;color:white}.fixture-nav a{color:white}</style></head><body><nav class="fixture-nav" aria-label="Navigasi portal"><a href="'.$navHref.'">'.$navLabel.'</a></nav><main class="fixture-shell">'.$markup.'</main></body></html>';
    } else {
        // Full-page templates already provide their own document shell.
        if (!preg_match('/<html\b/i', $markup)) {
            $markup = '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="'.$cssHref.'"></head><body>'.$markup.'</body></html>';
        } elseif ($cssTag && !str_contains($markup, 'data-fixture-source')) {
            $markup = preg_replace('/<\/head>/i', $cssTag.'</head>', $markup, 1);
        }
    }
    $markup = str_replace(['{{', '}}'], ['', ''], $markup);
    file_put_contents($out.'/'.$name.'.html', $markup);
    echo "COMPILED_MARKUP_FIXTURE {$name} <= {$relative}\n";
}
