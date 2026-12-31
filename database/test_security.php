<?php

declare(strict_types=1);

require __DIR__ . '/local_only.php';
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\{AdminCertificate, Auth, AuthUser, Config, Csrf, Database, RateLimit, Request, Response, Router, SecurityHeaders, Tenant, Validator, View};
use App\Exceptions\{BusinessRuleException, HttpException};
use App\Repositories\{BusRepository, FuelLogRepository};
use App\Services\DocumentService;

function verify(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    echo "OK: $label\n";
}

$tmp = sys_get_temp_dir() . '/tpv-test-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
try {
    $tenant = new Tenant(1, 'Test');
    $file = "$tmp/plain.txt";
    file_put_contents($file, 'Ordinary text file');
    try {
        (new DocumentService($tenant, $tmp))->store($file, 'picture.png', 'company', null, 'photo', 1);
        verify(false, 'Unexpected upload acceptance');
    } catch (BusinessRuleException $e) {
        verify($e->ruleCode() === 'DOCUMENT_MIME_REJECTED', 'Content, not filename, decides MIME');
    }
    try {
        (new FuelLogRepository($tenant))->record(['bus_id' => 1, 'filled_at' => '2025-01-01 12:00:00', 'liters' => 10, 'unit_price' => 5, 'total_amount' => 1]);
        verify(false, 'Unexpected fuel total acceptance');
    } catch (BusinessRuleException $e) {
        verify($e->ruleCode() === 'FUEL_TOTAL_MISMATCH', 'Inconsistent ledger total rejected before DB access');
    }
    foreach (['short', str_repeat('é', 37), [], str_repeat('a', 16) . "\0"] as $bad) {
        verify(Validator::make(['p' => $bad], ['p' => 'required|password'])->fails(), 'Invalid new password rejected');
    }
    verify(!Validator::make(['p' => str_repeat('é', 36)], ['p' => 'required|password'])->fails(), '72-byte boundary accepted');
    $r = new Router();
    (require BASE_PATH . '/app/Routes/web.php')($r);
    try {
        $r->dispatch(new Request('POST', '/login'));
        verify(false, 'Missing CSRF accepted');
    } catch (HttpException $e) { verify($e->status() === 403, 'Login requires CSRF'); }
    $token = Csrf::token(); Csrf::rotate();
    verify(!Csrf::verify($token) && Csrf::verify(Csrf::token()), 'Rotated CSRF token invalidates old token');
    $support = new AuthUser(1, null, 'platform', 'tester@example.invalid', 'Test', 'Support', 'platform_support', 'Support', ['platform.companies.view']);
    (new ReflectionProperty(Auth::class, 'user'))->setValue(null, $support);
    foreach (['activate', 'reject'] as $action) {
        try {
            $r->dispatch(new Request('POST', "/admin/companies/$action", [], ['_csrf' => Csrf::token()]));
            verify(false, 'Support mutation accepted');
        } catch (HttpException $e) { verify($e->status() === 403, "Support cannot $action companies"); }
    }
    $view = ['companiesCount'=>1, 'plansCount'=>0, 'plans'=>[], 'pendingCompanies'=>[['id'=>1, 'name'=>'Transport <Est>']], 'activeCompanies'=>[]];
    $html = View::render('admin/dashboard', $view + ['user'=>$support]);
    verify(str_contains($html, 'Transport &lt;Est&gt;') && !str_contains($html, '/admin/companies/activate'), 'Support dashboard escapes names and omits write forms');
    $admin = new AuthUser(2, null, 'platform', 'admin@example.invalid', 'Test', 'Admin', 'super_admin', 'Admin');
    verify(str_contains(View::render('admin/dashboard', $view + ['user'=>$admin]), '/admin/companies/activate'), 'Admin dashboard renders protected forms');
    if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $db = new PDO('sqlite::memory:');
        (new ReflectionProperty(Database::class, 'pdo'))->setValue(null, $db);
        $name = "Entreprise d'Oran";
        verify(Database::selectOne('SELECT ? AS name', [$name])['name'] === $name, 'PDO binding preserves quoted text as data');
        $db->exec('CREATE TABLE buses (id INTEGER PRIMARY KEY, company_id INTEGER, deleted_at TEXT, status TEXT)');
        Database::execute('INSERT INTO buses (id, company_id, status) VALUES (?, ?, ?), (?, ?, ?)', [1, 1, 'active', 2, 2, 'active']);
        $repo = new BusRepository($tenant);
        verify($repo->find(1) !== null && $repo->find(2) === null, 'Repository scopes lookups to current company');
        try {
            $repo->update(2, ['status' => 'maintenance']);
            verify(false, 'Cross-company update accepted');
        } catch (HttpException $e) {
            verify($e->status() === 404 && Database::selectOne('SELECT status FROM buses WHERE id = ?', [2])['status'] === 'active', 'Cross-company write refused without mutation');
        }
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, company_id INTEGER, user_type TEXT, email TEXT, first_name TEXT, last_name TEXT, status TEXT, password_hash TEXT, deleted_at TEXT)');
        $db->exec('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER)');
        $db->exec('CREATE TABLE roles (id INTEGER, code TEXT, name TEXT)');
        $db->exec('CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER)');
        $db->exec('CREATE TABLE permissions (id INTEGER, code TEXT)');
        $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        Database::execute('INSERT INTO users VALUES (1, NULL, ?, ?, ?, ?, ?, ?, NULL)', ['platform','test@example.invalid','Test','Support','active',$hash]);
        \App\Core\Session::set('user_id', 1);
        \App\Core\Session::set('credential_stamp', hash('sha256', $hash));
        $boot = new ReflectionProperty(Auth::class, 'booted');
        $cached = new ReflectionProperty(Auth::class, 'user');
        $boot->setValue(null, false); $cached->setValue(null, null);
        verify(Auth::check(), 'Existing session with matching credential stamp accepted');
        Database::execute('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 1]);
        $boot->setValue(null, false); $cached->setValue(null, null);
        verify(!Auth::check(), 'Password reset invalidates prior session');
    }
    putenv('ADMIN_MTLS_REQUIRED=true');
    verify(!AdminCertificate::allows(1, 'platform') && AdminCertificate::allows(3, 'company'), 'Platform MFA fails closed without client certificate');
    putenv('APP_ENV=production'); putenv('APP_DEBUG=true'); Config::init(BASE_PATH);
    $https = new Request('GET', '/', [], [], [], ['HTTPS' => 'on']);
    $headers = SecurityHeaders::apply(Response::html(''), $https);
    verify(!Config::isDebug() && $headers->getHeader('Strict-Transport-Security') !== null && $headers->getHeader('Access-Control-Allow-Origin') === null, 'Production debug off, HSTS on, no cross-origin grant');
    Config::init($tmp);
    $req = new Request('POST', '/login');
    for ($i=0; $i<15; ++$i) { RateLimit::check($req); }
    try {
        RateLimit::check($req);
        verify(false, 'Rate limit missing');
    } catch (HttpException $e) { verify($e->status() === 429 && (int)$e->headers()['Retry-After'] > 0, 'Login budget returns 429 and Retry-After'); }
    try {
        RateLimit::check($req);
        verify(false, 'Budget reset too early');
    } catch (HttpException $e) { verify($e->status() === 429, 'Exhausted budget remains closed'); }
    RateLimit::check(new Request('GET', '/login'));
    RateLimit::check(new Request('POST', '/login', [], [], [], ['REMOTE_ADDR'=>'192.0.2.2']));
    echo "OK: independent client budget and normal GET\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    $failed = true;
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($tmp);
}
exit(isset($failed) ? 1 : 0);
