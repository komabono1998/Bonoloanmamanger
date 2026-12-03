<?php
/**
 * Organisations (tenants). Every organisation has its OWN database, file storage and backups, so no query can ever reach another
 * organisation's data. The database configured in the environment is the "primary" one: it holds the original organisation and the
 * registry of the others (table `tenants`). A request is bound to one organisation by its code (cookie / form field) before any
 * data is read, and a signed-in session is only valid for the organisation it was created in.
 */

/** Current organisation row, or null for the primary one. */
function tenant(): ?array { return $GLOBALS['__tenant'] ?? null; }

function tenant_slug(): string { return tenant()['slug'] ?? ''; }

/** Switch the data layer to an organisation (null = the primary one). */
function tenant_use(?array $t): void
{
    $GLOBALS['__tenant'] = $t;
    $GLOBALS['__settings_dirty'] = true;
    if (function_exists('bd_changed')) bd_changed();
    if (function_exists('branches_changed')) branches_changed();
    if (function_exists('reset_user_caches')) reset_user_caches();
    $GLOBALS['__user'] = null;
}

/** Run something against the primary database (registry, shared sessions) without disturbing the current organisation. */
function in_primary(callable $fn)
{
    $keep = $GLOBALS['__tenant'] ?? null;
    $GLOBALS['__tenant'] = null;
    $GLOBALS['__settings_dirty'] = true;   // settings are per organisation: reload them when the organisation changes, and again when it changes back
    try { return $fn(); } finally { $GLOBALS['__tenant'] = $keep; $GLOBALS['__settings_dirty'] = true; }
}

function tenant_valid_slug(string $s): bool { return preg_match('/^[a-z0-9][a-z0-9-]{2,23}$/', $s) === 1; }

/** Query part that keeps one organisation's cached pictures from being shown for another's on a shared device (same record numbers, different organisation). */
function tenant_cache_tag(): array { return tenant() ? ['o' => tenant()['slug']] : []; }

/** Subfolder for per-organisation files (uploads, backups). */
function tenant_dir_suffix(): string { return tenant() ? '/t_' . tenant()['slug'] : ''; }

final class Tenancy
{
    private const RESERVED = ['default', 'admin', 'api', 'www', 'app', 'login', 'register', 'setup', 'support', 'system', 'bono', 'root', 'test'];

    // ------------------------------------------------------------------ the organisation code
    private static array $issued = [];
    private const CODE_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // no 0/O/1/I/L: nothing to misread on a phone screen

    /** Letters and digits only, capitals: how a typed code is compared (EMG-7KQ3, emg 7kq3 and EMG7KQ3 are the same code). */
    public static function normalizeCode(string $s): string { return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $s)); }

    /** A new code such as EMG-7KQ3: up to three letters from the name, then four random characters. Not used by any other organisation. */
    public static function newCode(string $name): string
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', implode('', array_map(fn($w) => substr($w, 0, 1), preg_split('/\s+/', trim($name)) ?: []))));
        if (strlen($letters) < 3) $letters = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name) . 'ORG', 0, 3));
        $prefix = substr($letters, 0, 3);
        $taken = self::inPrimary(fn() => array_merge(array_column(rows('SELECT org_code FROM tenants WHERE org_code IS NOT NULL'), 'org_code'), [(string)val("SELECT value FROM settings WHERE key = 'org_code'")]));
        $taken = array_merge(array_map([self::class, 'normalizeCode'], $taken), self::$issued);   // and none handed out earlier in this same request
        do {
            $tail = ''; for ($i = 0; $i < 4; $i++) $tail .= self::CODE_CHARS[random_int(0, strlen(self::CODE_CHARS) - 1)];
            $code = $prefix . '-' . $tail;
        } while (in_array(self::normalizeCode($code), $taken, true));
        self::$issued[] = self::normalizeCode($code);
        return $code;
    }

    /** The main organisation's code. Made the first time it is needed and then never changed. */
    public static function primaryCode(): string
    {
        return (string)self::inPrimary(function () {
            $c = (string)val("SELECT value FROM settings WHERE key = 'org_code'");
            if ($c !== '' || !is_installed()) return $c;
            $c = self::newCode(business_name());
            q("INSERT INTO settings(key, value, updated_at) VALUES ('org_code', ?, ?) ON CONFLICT(key) DO NOTHING", [$c, now()]);
            $GLOBALS['__settings_dirty'] = true;
            return (string)val("SELECT value FROM settings WHERE key = 'org_code'");
        });
    }

    /** Give every organisation its code and make sure each organisation's own database carries the same code, so the registry and the data always agree. */
    public static function ensureCodes(): void
    {
        self::primaryCode();
        $keepUser = $GLOBALS['__user'] ?? null; $orig = tenant();
        foreach (self::all() as $t) {
            if ($t['status'] === 'failed') continue;
            try {
                tenant_use($t);
                if ((string)val("SELECT value FROM settings WHERE key = 'org_code'") === '') q("INSERT INTO settings(key, value, updated_at) VALUES ('org_code', ?, ?) ON CONFLICT(key) DO NOTHING", [$t['org_code'], now()]);
            } catch (Throwable $e) { /* an unreadable organisation is reported on the Organisations page */ }
        }
        tenant_use($orig); $GLOBALS['__user'] = $keepUser;
    }

    /** Inside the organisation's own database: record its code there if it has none yet (organisations made before codes existed). */
    public static function adoptOwnCode(array $t): void
    {
        try { if ((string)val("SELECT value FROM settings WHERE key = 'org_code'") === '' && !empty($t['org_code'])) q("INSERT INTO settings(key, value, updated_at) VALUES ('org_code', ?, ?) ON CONFLICT(key) DO NOTHING", [$t['org_code'], now()]); } catch (Throwable $e) { error_log($e->getMessage()); }
    }

    /** Does the code in the registry equal the code stored inside the organisation's own database? (null = cannot be read) */
    public static function recordMatches(array $t): ?bool
    {
        $keepUser = $GLOBALS['__user'] ?? null; $orig = tenant();
        try { tenant_use($t); $in = (string)val("SELECT value FROM settings WHERE key = 'org_code'"); return $in !== '' && self::normalizeCode($in) === self::normalizeCode((string)$t['org_code']); }
        catch (Throwable $e) { return null; }
        finally { tenant_use($orig); $GLOBALS['__user'] = $keepUser; }
    }

    /** Does what was typed name the MAIN organisation (by its code, its name or its institution code)? */
    public static function isMainInput(string $input): bool
    {
        $n = self::normalizeCode($input);
        if ($n === '') return false;
        return (bool)self::inPrimary(function () use ($n) {
            try { return is_installed() && in_array($n, array_filter([self::normalizeCode(self::primaryCode()), self::normalizeCode(business_name()), self::normalizeCode((string)setting('institution_code'))]), true); } catch (Throwable $e) { return false; }
        });
    }

    /** Every organisation in which this e-mail address belongs to an active user: [[name, code]]. Used only to e-mail the person their own codes. */
    public static function orgsForEmail(string $email): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [];
        $orig = tenant(); $out = [];
        $all = array_merge([null], array_values(array_filter(self::all(), fn($t) => $t['status'] === 'active')));
        foreach ($all as $t) {
            try {
                tenant_use($t);
                if ((int)val("SELECT COUNT(*) FROM users WHERE status = 'active' AND lower(email) = ?", [$email])) $out[] = [business_name(), $t ? $t['org_code'] : self::primaryCode()];
            } catch (Throwable $e) { /* an organisation that cannot be read is skipped */ }
        }
        tenant_use($orig);
        return $out;
    }

    /** At most 5 lookups per address per hour. */
    public static function lookupAllowed(): bool
    {
        return (bool)in_primary(function () {
            $n = (int)val('SELECT COUNT(*) FROM org_lookups WHERE ip = ? AND at > ?', [client_ip(), date('Y-m-d H:i:s', time() - 3600)]);
            if ($n >= 5) return false;
            q('INSERT INTO org_lookups(ip, at) VALUES (?, ?)', [client_ip(), now()]);
            return true;
        });
    }

    /** Does the sign-in page list the organisations and their codes? On except in production, where it is off unless SHOW_ORG_LIST=1 (the list tells strangers who uses the system). */
    public static function listVisible(): bool
    {
        $s = self::platformSetting('show_org_list');
        if ($s === '1' || $s === '0') return $s === '1';
        $v = env('SHOW_ORG_LIST');
        return $v === null || $v === '' ? !is_production() : $v === '1';
    }

    /** [name, code] for every active organisation; the main one has an empty code. */
    public static function directory(): array
    {
        $out = [[business_name_primary(), self::primaryCode()]];
        foreach (self::all() as $t) if ($t['status'] === 'active') $out[] = [$t['name'], $t['org_code']];
        return $out;
    }

    /** A platform-wide choice made by the main organisation's administrator (Administration -> Organisations). '' = follow the server default. */
    public static function platformSetting(string $key): string
    {
        return (string)in_primary(function () use ($key) { try { return setting($key); } catch (Throwable $e) { return ''; } });
    }

    public static function enabled(): bool
    {
        $s = self::platformSetting('allow_org_registration');
        if ($s === '1' || $s === '0') return $s === '1';
        $v = env('SELF_REGISTRATION');
        return $v === null || $v === '' ? !is_production() : $v === '1';
    }

    /** May a person sign in with just their e-mail address and password, without typing the organisation code? */
    public static function emailDiscovery(): bool { return self::platformSetting('email_org_discovery') !== '0'; }

    /**
     * Sign-in with an e-mail address and no organisation code: the organisations whose active user with this address has this password.
     * Nothing is revealed unless the password is right.
     */
    public static function organisationsForCredentials(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') return [];
        $orig = tenant(); $found = [];
        foreach (self::all() as $t) {
            if ($t['status'] !== 'active') continue;
            try {
                tenant_use($t);
                $u = row("SELECT password_hash FROM users WHERE status = 'active' AND lower(email) = ? ORDER BY id LIMIT 1", [$email]);
                if ($u && password_verify($password, $u['password_hash'])) $found[] = $t;
            } catch (Throwable $e) { /* unreadable organisation: skipped */ }
        }
        tenant_use($orig);
        return $found;
    }

    private static function inPrimary(callable $fn) { return in_primary($fn); }

    /** The organisation a person typed: its code, or its name (any capitals, extra spaces or dashes). Null if there is none. */
    public static function resolve(string $input): ?array
    {
        $in = strtolower(trim($input));
        if ($in === '') return null;
        $code = self::normalizeCode($in);
        foreach (self::all() as $t) if ($t['status'] === 'active' && self::normalizeCode((string)$t['org_code']) === $code) return $t;   // the organisation code
        if ($t = self::find($in)) return $t;
        $flat = fn(string $s) => preg_replace('/[^a-z0-9]+/', '', strtolower($s));
        foreach (self::all() as $t) if ($t['status'] === 'active' && ($flat($t['name']) === $flat($in) || $flat($t['slug']) === $flat($in))) return $t;
        return null;
    }

    public static function find(string $slug): ?array
    {
        if (!tenant_valid_slug($slug)) return null;
        return self::inPrimary(function () use ($slug) {
            try { return row("SELECT * FROM tenants WHERE slug = ? AND status = 'active'", [$slug]) ?: null; } catch (Throwable $e) { return null; }
        });
    }

    public static function all(): array
    {
        return self::inPrimary(function () {
            try {
                $list = rows('SELECT * FROM tenants ORDER BY id');
                $missing = false;
                foreach ($list as $t) if (empty($t['org_code'])) { q('UPDATE tenants SET org_code = ? WHERE id = ?', [self::newCode($t['name']), $t['id']]); $missing = true; }
                return $missing ? rows('SELECT * FROM tenants ORDER BY id') : $list;
            } catch (Throwable $e) { return []; }
        });
    }

    /** Is the primary organisation installed (so that new organisations are separate workspaces)? */
    public static function primaryInstalled(): bool
    {
        return self::inPrimary(fn() => is_installed());
    }

    public static function slugFromName(string $name): string
    {
        $s = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        return substr($s, 0, 24);
    }

    /** Create a new organisation: its own database, its first branch and its System Administrator. Returns the slug. */
    public static function create(string $name, string $slug, string $adminName, string $username, string $email, string $password, string $branchName = 'Head Office', string $branchCode = 'HQ', array $profile = [], bool $trusted = false): string
    {
        must(self::primaryInstalled(), 'Set up the first organisation before adding others.');
        $name = clean($name); $slug = strtolower(trim($slug));
        must($name !== '', 'Organisation name is required.');
        must(tenant_valid_slug($slug), 'The organisation code must be 3-24 lowercase letters, numbers or dashes, starting with a letter or number.');
        must(!in_array($slug, self::RESERVED, true), 'That organisation code is reserved. Choose another.');
        must($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) !== false, 'Enter a valid email address.');
        password_policy_check($password);
        $ip = client_ip();
        self::inPrimary(function () use ($slug, $ip, $trusted) {
            must(!val('SELECT COUNT(*) FROM tenants WHERE slug = ?', [$slug]), 'That organisation code is already taken.');
            must($trusted || (int)val('SELECT COUNT(*) FROM tenants WHERE created_ip = ? AND created_at > ?', [$ip, date('Y-m-d H:i:s', time() - 3600)]) < 3, 'Too many organisations were created from this address recently. Try again later.');
        });
        $code = self::newCode($name);
        $row = ['slug' => $slug, 'name' => $name, 'org_code' => $code, 'driver' => db_driver(), 'status' => 'active', 'created_at' => now(), 'created_ip' => $ip];
        if (db_is_pg()) {
            $row['db_name'] = 'bono_t_' . str_replace('-', '_', $slug);
            self::createPgDatabase($row['db_name']);
        } else {
            $dir = dirname(primary_db_path()) . '/tenants';
            if (!is_dir($dir)) mkdir($dir, 0775, true);
            $row['db_name'] = 'tenants/' . $slug . '.sqlite';
            must(!file_exists(dirname(primary_db_path()) . '/' . $row['db_name']), 'That organisation code is already taken.');
        }
        $id = self::inPrimary(fn() => insert('tenants', $row));
        $t = $row + ['id' => $id];
        $keep = tenant();
        try {
            tenant_use($t);
            migrate();
            $_SESSION = $_SESSION ?? [];
            q("INSERT INTO settings(key, value, updated_at) VALUES ('org_code', ?, ?) ON CONFLICT(key) DO NOTHING", [$code, now()]);
            $uid = install_system($name, $adminName, $username, $password, $branchName ?: 'Head Office', $branchCode ?: 'HQ', $profile);
            if ($email !== '') q('UPDATE users SET email = ? WHERE id = ?', [$email, $uid]);
            if ($trusted) q('UPDATE users SET must_change_password = 1 WHERE id = ?', [$uid]);
        } catch (Throwable $e) {
            tenant_use($keep);
            self::inPrimary(fn() => q("UPDATE tenants SET status = 'failed' WHERE id = ?", [$id]));
            throw $e;
        }
        tenant_use($keep);
        return $slug;
    }

    private static function createPgDatabase(string $db): void
    {
        must(preg_match('/^[a-z0-9_]{3,60}$/', $db) === 1, 'Invalid database name.');
        $dsn = 'pgsql:host=' . env('DB_HOST', 'localhost') . ';port=' . env('DB_PORT', '5432') . ';dbname=' . env('DB_ADMIN_DB', 'postgres') . ';sslmode=' . env('DB_SSLMODE', is_production() ? 'require' : 'prefer');
        try {
            $pdo = new PDO($dsn, (string)env('DB_USER', 'postgres'), (string)env('DB_PASSWORD', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('CREATE DATABASE "' . $db . '"');
        } catch (PDOException $e) {
            error_log($e->getMessage());
            throw new AppError('The database server refused to create a workspace. The database user needs the CREATEDB privilege (or choose another organisation code if this one exists).');
        }
    }
}

/**
 * Bind this web request to an organisation before any data is read. The organisation comes from the "org" form field / query
 * parameter (login and register pages) or the remembered cookie. Unknown codes fall back to the primary organisation.
 */
function tenant_boot(): void
{
    if (PHP_SAPI === 'cli') return;
    $given = strtolower(trim((string)($_POST['org'] ?? $_GET['org'] ?? '')));
    $explicit = isset($_POST['org']) || isset($_GET['org']);
    $slug = $explicit ? $given : strtolower((string)($_COOKIE['bono_org'] ?? ''));
    if ($slug === '' || $slug === 'default') {
        if ($explicit) remember_organisation('default');   // the main organisation is remembered on this device too
        return;
    }
    $t = Tenancy::resolve($slug);
    if (!$t) {
        // the main organisation may also be named by its own name or code
        try { if ($explicit && Tenancy::isMainInput($slug)) { remember_organisation('default'); return; } } catch (Throwable $e) {}
        $GLOBALS['__tenant_unknown'] = $slug;
        return;
    }
    $slug = $t['slug'];
    tenant_use($t);
    if ($explicit) remember_organisation($slug);
}

/** Remember the organisation on this device (a year), so its sign-in page names it and nobody has to type a code again. 'default' = the main organisation. */
function remember_organisation(string $slug): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    setcookie('bono_org', $slug, ['expires' => time() + 86400 * 365, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => request_is_https()]);
    $_COOKIE['bono_org'] = $slug;
}

/** Has this device been told which organisation it belongs to? (Remembered from a sign-in, a sign-up or a link.) */
function organisation_remembered(): bool
{
    return tenant() !== null || strtolower((string)($_COOKIE['bono_org'] ?? '')) === 'default';
}

/** Name of the main organisation, whichever organisation this request is bound to. */
function business_name_primary(): string
{
    return in_primary(function () { try { return business_name(); } catch (Throwable $e) { return 'Main organisation'; } });
}

/** The public code of the organisation this request belongs to (what staff type to sign in). */
function org_code(): string
{
    $t = tenant();
    return $t ? (string)($t['org_code'] ?? '') : Tenancy::primaryCode();
}
