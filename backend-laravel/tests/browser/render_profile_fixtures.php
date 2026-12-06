<?php
/**
 * Compile the real Blade profile templates into isolated browser fixtures.
 * This deliberately does not bootstrap Laravel, connect to a database, or mutate app data.
 */
require dirname(__DIR__, 2).'/vendor/autoload.php';

use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\Compilers\BladeCompiler;

final class ProfileFixtureSession
{
    public function has(string $key): bool { return false; }
    public function get(string $key, mixed $default = null): mixed { return $default; }
}

final class ProfileFixtureEnvironment
{
    private array $loops = [];
    public function addLoop($data): void { $this->loops[] = ['index' => 0, 'count' => count($data)]; }
    public function incrementLoopIndices(): void { $i = array_key_last($this->loops); if ($i !== null) $this->loops[$i]['index']++; }
    public function getLastLoop(): array { return $this->loops[array_key_last($this->loops)] ?? []; }
    public function popLoop(): void { array_pop($this->loops); }
}

final class ProfileFixtureErrors
{
    public function getBag(?string $bag = null): self { return $this; }
    public function has(string $key): bool { return false; }
    public function first(string $key): ?string { return null; }
}

$container = new Container();
Container::setInstance($container);
$container->instance('session', new ProfileFixtureSession());

$compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir().'/cbt-profile-blade-cache');
$errors = new ProfileFixtureErrors();
$tenant = (object) ['name' => 'Madrasah Uji Browser', 'short_name' => 'MUB', 'code' => 'MUB-001'];
$user = (object) [
    'name' => 'Nama Pengguna Uji', 'username' => 'uji.browser', 'email' => 'uji@example.invalid',
    'is_active' => true, 'created_at' => Carbon::parse('2026-08-01 09:00:00'), 'last_login_at' => Carbon::parse('2026-11-28 08:30:00'),
    'tenant_id' => 'tenant-fixture',
];

$fixtures = [
    'admin' => [
        'path' => 'resources/views/livewire/admin/profile.blade.php',
        'profile' => null,
        'rombels' => collect(),
    ],
    'guru' => [
        'path' => 'resources/views/livewire/teacher/portal-profile.blade.php',
        'profile' => (object) [
            'full_name' => 'Guru Uji Playwright', 'gender' => 'F', 'employment_status' => 'PNS',
            'employee_identifier' => '3174000000001234', 'nip' => '198001012005012001',
            'nik' => null, 'nuptk' => '1234567890123456', 'phone' => '081234567890',
        ],
        'rombels' => collect(),
    ],
    'siswa' => [
        'path' => 'resources/views/livewire/student/profile.blade.php',
        'profile' => (object) [
            'full_name' => 'Siswa Uji Playwright', 'gender' => 'M', 'birth_place' => 'Jakarta',
            'birth_date' => '2014-05-17', 'parent_name' => 'Orang Tua Uji', 'phone' => '081234567891',
            'address' => 'Jl. Contoh Uji Browser No. 1', 'nis' => '15001', 'nisn' => '0123456789',
        ],
        'rombels' => new Collection([(object) ['id' => 'rombel-fixture', 'name' => 'VI-A']]),
    ],
];

$outDir = __DIR__.'/.artifacts';
if (! is_dir($outDir) && ! mkdir($outDir, 0775, true) && ! is_dir($outDir)) {
    throw new RuntimeException('Cannot create browser fixture directory.');
}

foreach ($fixtures as $name => $data) {
    $source = file_get_contents(dirname(__DIR__, 2).'/'.$data['path']);
    if ($source === false) throw new RuntimeException('Cannot read Blade template: '.$data['path']);
    $compiled = $compiler->compileString($source);

    $profile = $data['profile'];
    $rombels = $data['rombels'];
    $__env = new ProfileFixtureEnvironment();
    ob_start();
    eval('?>'.$compiled);
    $content = (string) ob_get_clean();

    $nav = match ($name) {
        'admin' => '<nav aria-label="Navigasi Admin"><a href="#profil">Profil Admin</a></nav>',
        'guru' => '<nav aria-label="Navigasi Guru"><a href="#profil">Profil Guru</a></nav>',
        default => '<nav aria-label="Navigasi Siswa"><a href="#ujian">Ujian Saya</a><a href="#profil">Profil Saya</a></nav>',
    };
    $studentCssPath = dirname(__DIR__, 2).'/public/css/student-portal.css';
$studentCss = is_file($studentCssPath) ? file_get_contents($studentCssPath) : '';
$css = '<style>body{margin:0;padding:1rem;background:#f4f7f6;color:#172b25;font-family:system-ui,sans-serif}header{margin-bottom:1rem}nav{display:flex;gap:.75rem;padding:.75rem;background:#103b30;color:#fff}nav a{color:inherit}main{max-width:1100px;margin:auto}</style><style>'.$studentCss.'</style>';
    $document = '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Profil '.ucfirst($name).' - Fixture Playwright</title>'.$css.'</head><body><header>'.$nav.'</header><main id="profil">'.$content.'</main></body></html>';
    file_put_contents($outDir.'/'.$name.'.html', $document);
    echo strtoupper($name)." fixture compiled from real Blade template\n";
}
