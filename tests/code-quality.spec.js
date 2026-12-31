/**
 * Code Quality Test Suite — 15 static-analysis tests
 *
 * No browser, database, or shell commands required.
 * Reads source files and verifies project rules that are too subtle
 * for linters alone.
 *
 * Run:
 *   /tmp/run-e2e.sh tests/code-quality.spec.js \
 *     --config=tests/playwright.config.js --workers=1
 *
 * Or directly (no DB env vars needed):
 *   npx playwright test tests/code-quality.spec.js --config=tests/playwright.config.js
 */

const { test, expect } = require('@playwright/test');
const fs   = require('fs');
const path = require('path');
const {
    parseCreateTableNames,
    parseCreateTableColumns,
    parseBundledPluginNames,
    readBundledPlugins,
} = require('./helpers/source-expectations');

const ROOT = path.resolve(__dirname, '..');

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Normalize Slim route placeholders so a documented `GET /x/{id}` and a code
 * route `->get('/x/{id:\d+}', ...)` compare equal: first drop any inline regex
 * constraint ({name:regex} -> {name}), then collapse every placeholder to {}.
 *
 * Both patterns require an identifier-like placeholder name. A broad
 * `[^}:]+` would also swallow whole PHP blocks that happen to contain no
 * colon (`if ($x) { $app->get('/api/v1/foo', $h); }` -> `if ($x) {}`),
 * silently deleting routes from the normalized sources.
 */
function stripRoutePlaceholders(source) {
    return source
        .replace(/\{([A-Za-z_][A-Za-z0-9_]*):[^}]+\}/g, '{$1}')
        .replace(/\{[A-Za-z_][A-Za-z0-9_]*\}/g, '{}');
}

/**
 * Remove PHP comments (`//`, `#`, `/* … *​/`) while preserving string
 * literals — string-aware so `'https://…'` is never truncated. Route
 * regexes must only ever match real code: without this, a commented-out
 * `$app->get('/api/v1/foo', …)` would still satisfy the route checks.
 */
function stripPhpComments(source) {
    let out = '';
    let quote = null;
    let escaped = false;
    let lineComment = false;
    let blockComment = false;
    for (let i = 0; i < source.length; i++) {
        const ch = source[i];
        const next = source[i + 1] ?? '';
        if (lineComment) {
            if (ch === '\n') { lineComment = false; out += ch; }
            continue;
        }
        if (blockComment) {
            if (ch === '*' && next === '/') { blockComment = false; i++; }
            continue;
        }
        if (quote !== null) {
            out += ch;
            if (escaped) { escaped = false; continue; }
            if (ch === '\\') { escaped = true; continue; }
            if (ch === quote) quote = null;
            continue;
        }
        if (ch === '/' && next === '/') { lineComment = true; i++; continue; }
        if (ch === '#') { lineComment = true; continue; }
        if (ch === '/' && next === '*') { blockComment = true; i++; continue; }
        if (ch === "'" || ch === '"' || ch === '`') { quote = ch; out += ch; continue; }
        out += ch;
    }
    return out;
}

/** Walk dir recursively, return absolute paths matching ext. */
function glob(relDir, ext, excludeSegments = []) {
    const results = [];
    function walk(dir) {
        let entries;
        try { entries = fs.readdirSync(dir, { withFileTypes: true }); } catch { return; }
        for (const e of entries) {
            const full = path.join(dir, e.name);
            if (excludeSegments.some(seg => full.includes(sep + seg + sep) || full.endsWith(sep + seg))) continue;
            if (e.isDirectory()) walk(full);
            else if (e.isFile() && e.name.endsWith(ext)) results.push(full);
        }
    }
    const sep = path.sep;
    walk(path.join(ROOT, relDir));
    return results;
}

/** Return { file, line, text }[] for all pattern matches across files. */
function grepFiles(relDir, pattern, ext = '.php', excludeSegments = []) {
    const re   = new RegExp(pattern);
    const hits = [];
    for (const file of glob(relDir, ext, excludeSegments)) {
        const lines = fs.readFileSync(file, 'utf-8').split('\n');
        lines.forEach((line, i) => {
            if (re.test(line)) hits.push({ file: path.relative(ROOT, file), line: i + 1, text: line.trim() });
        });
    }
    return hits;
}

/** PHP-compatible version_compare for Pinakes stable/alpha/beta/RC versions. */
function versionLte(a, b) {
    const parse = value => {
        const match = /^(\d+(?:\.\d+)*)(?:-(alpha|beta|rc)\.(\d+))?$/.exec(value);
        if (!match) throw new Error(`Unsupported Pinakes version: ${value}`);
        return {
            core: match[1].split('.').map(Number),
            channel: match[2] ?? null,
            sequence: match[3] === undefined ? 0 : Number(match[3]),
        };
    };
    const pa = parse(a);
    const pb = parse(b);
    const coreLength = Math.max(pa.core.length, pb.core.length);
    for (let i = 0; i < coreLength; i++) {
        const na = pa.core[i] ?? 0;
        const nb = pb.core[i] ?? 0;
        if (na < nb) return true;
        if (na > nb) return false;
    }
    if (pa.channel === null || pb.channel === null) {
        return pa.channel !== null || pb.channel === null; // prerelease < stable; equal stable <= stable
    }
    const rank = { alpha: 0, beta: 1, rc: 2 };
    if (rank[pa.channel] < rank[pb.channel]) return true;
    if (rank[pa.channel] > rank[pb.channel]) return false;
    return pa.sequence <= pb.sequence;
}

// ── Tests ─────────────────────────────────────────────────────────────────────

test.describe.serial('Code Quality — 15 static analysis tests', () => {

    // ── 1. Migration version guard ────────────────────────────────────────────

    test('1. All migrate_*.sql have version ≤ version.json (silent-skip guard)', () => {
        const target  = JSON.parse(fs.readFileSync(path.join(ROOT, 'version.json'), 'utf-8')).version;
        const migrDir = path.join(ROOT, 'installer', 'database', 'migrations');
        const files   = fs.readdirSync(migrDir)
            .filter(f => /^migrate_\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.\d+)?\.sql$/.test(f));

        expect(versionLte('0.7.64-rc.1', '0.7.64')).toBe(true);
        expect(versionLte('0.7.64', '0.7.64-rc.1')).toBe(false);
        expect(versionLte('0.7.65', '0.7.64-rc.1')).toBe(false);
        expect(versionLte('0.7.64-alpha.2', '0.7.64-beta.1')).toBe(true);
        expect(versionLte('0.7.64-beta.2', '0.7.64-rc.1')).toBe(true);

        const violations = files.filter(f => {
            const v = f.replace('migrate_', '').replace('.sql', '');
            return !versionLte(v, target);
        });

        expect(violations,
            `Migration files newer than release ${target} (would be silently skipped):\n${violations.join('\n')}`
        ).toHaveLength(0);
    });

    // ── 2. Dynamic schema expectations ───────────────────────────────────────

    test('2. Dynamic schema parser covers every CREATE TABLE form without hardcoded lists', () => {
        const specFile  = fs.readFileSync(path.join(__dirname, 'schema-integrity.spec.js'), 'utf-8');
        const installer = fs.readFileSync(path.join(ROOT, 'installer', 'classes', 'Installer.php'), 'utf-8');
        const pluginManager = fs.readFileSync(path.join(ROOT, 'app', 'Support', 'PluginManager.php'), 'utf-8');
        const schemaSQL  = fs.readFileSync(path.join(ROOT, 'installer', 'database', 'schema.sql'), 'utf-8');
        const statementCount = (schemaSQL.match(/^\s*CREATE\s+TABLE\b/gim) ?? []).length;
        const fromSchema = parseCreateTableNames(schemaSQL);

        expect(fromSchema).toHaveLength(statementCount);
        expect(fromSchema).toContain('mobile_app_tokens'); // unquoted + IF NOT EXISTS
        expect(parseCreateTableNames(
            'CREATE TABLE `quoted_name` (id INT);\nCREATE TABLE IF NOT EXISTS unquoted_name (id INT);'
        )).toEqual(['quoted_name', 'unquoted_name']);
        // Columns: indented or not, quoted or not; index, key and constraint
        // lines (and their continuation lines) are not columns.
        expect(parseCreateTableColumns(
            'CREATE TABLE `t1` (\n  `id` int NOT NULL,\n`flush_left` date DEFAULT NULL,\nbare_left int,\n'
            + '  PRIMARY KEY (`id`),\nKEY `k` (`flush_left`),\n  CONSTRAINT `fk` FOREIGN KEY (`id`)\n    REFERENCES `t0` (`id`) ON DELETE CASCADE\n);\n'
            + 'CREATE TABLE IF NOT EXISTS t2 (\n    id INT,\n    note TEXT\n) ENGINE=InnoDB;'
        )).toEqual({ t1: ['id', 'flush_left', 'bare_left'], t2: ['id', 'note'] });
        expect(parseBundledPluginNames(
            "final class BundledPlugins { const LIST = [\n'a-plugin',\n// 'comment-only'\n'b-plugin',\n]; }"
        )).toEqual(['a-plugin', 'b-plugin']);
        expect(specFile).toContain('readCoreTablesFromSchema()');
        expect(specFile, 'schema-integrity must not reintroduce a hardcoded CORE_TABLES array')
            .not.toMatch(/const\s+CORE_TABLES\s*=\s*\[/);
        expect(installer).toContain('parseCreateTableNames($sql)');
        expect(installer, 'Installer must derive expectations from schema.sql')
            .not.toContain('EXPECTED_TABLES');

        // Bundled is a distribution/registration source, not an instruction to
        // activate every plugin on a fresh install. Defaults remain an explicit,
        // smaller product-policy set; optional auto-registrations remain off.
        const bundledPlugins = readBundledPlugins(ROOT);
        const defaultActivePlugins = [...installer.matchAll(/\$installPlugin\('([^']+)'/g)]
            .map(match => match[1]);
        expect(bundledPlugins).not.toBeNull();
        expect(defaultActivePlugins.length).toBeGreaterThan(0);
        expect(defaultActivePlugins.length).toBeLessThan(bundledPlugins.length);
        expect(defaultActivePlugins.every(plugin => bundledPlugins.includes(plugin))).toBe(true);
        expect(pluginManager).toContain('$isActiveValue = $isOptional ? 0 : 1;');
        const optInPlugins = bundledPlugins.filter((plugin) => {
            const manifest = JSON.parse(fs.readFileSync(
                path.join(ROOT, 'storage', 'plugins', plugin, 'plugin.json'),
                'utf-8'
            ));
            return manifest.metadata?.optional === true && !defaultActivePlugins.includes(plugin);
        });
        expect(optInPlugins.length, 'at least one bundled plugin must remain opt-in on fresh install')
            .toBeGreaterThan(0);

        const dynamicConsumers = [
            ['.github/workflows/ci-upgrade-smoke.yml', 'tables'],
            ['.github/workflows/ci-upgrade-smoke.yml', 'plugins'],
            ['bin/build-release.sh', 'plugins'],
        ];
        for (const [file, kind] of dynamicConsumers) {
            const source = fs.readFileSync(path.join(ROOT, file), 'utf-8');
            expect(source, `${file} must use the shared ${kind} source resolver`)
                .toContain(`list-source-expectations.php ${kind}`);
        }
        const releaseScript = fs.readFileSync(path.join(ROOT, 'scripts', 'create-release.sh'), 'utf-8');
        expect(releaseScript, 'release entry point must delegate source validation to the CI policy')
            .toContain('bash scripts/ci-verify-release-source.sh');
        const composerAt = releaseScript.indexOf('composer audit --locked --no-dev');
        expect(composerAt).toBeGreaterThan(-1);
        const auditAt = releaseScript.indexOf('REQUIRE_NPM_AUDIT=1 bash scripts/ci-npm-audit.sh');
        expect(auditAt).toBeGreaterThan(composerAt);
        const tagAt = releaseScript.indexOf('git tag -a');
        expect(auditAt, 'release entry point must audit npm dependencies').toBeGreaterThan(-1);
        expect(tagAt, 'dependencies must be audited before the immutable tag exists').toBeGreaterThan(auditAt);
        expect(releaseScript, 'release entry point must wait for the canonical workflow')
            .toContain('gh run watch');
        expect(releaseScript, 'release entry point must require immutable GitHub Releases before tagging')
            .toContain('immutable-releases');
        expect(releaseScript, 'release entry point must ignore stale workflow runs from a prior tag attempt')
            .toContain('.databaseId > $floor');
        expect(releaseScript, 'release entry point must verify the published release is immutable')
            .toContain("jq -r '.immutable'");
        expect(releaseScript, 'gh api cannot combine its mutually exclusive --slurp and --jq flags')
            .not.toMatch(/--slurp\s+\\?\s*--jq/);
        expect(releaseScript, 'release entry point must not build a second release archive')
            .not.toMatch(/git\s+archive|bin\/build-release\.sh/);
        expect(releaseScript, 'release entry point must not create, upload, or edit GitHub releases')
            .not.toMatch(/gh\s+release\s+(create|upload|edit)/);
        expect(fs.readFileSync(path.join(ROOT, 'bin', 'build-release.sh'), 'utf-8'))
            .toContain('BundledPlugins::LIST declares ${#bundled_plugins[@]}');
        const releaseFilter = fs.readFileSync(path.join(ROOT, '.rsync-filter'), 'utf-8');
        const archiveVerifier = fs.readFileSync(path.join(ROOT, 'scripts', 'ci-verify-release.sh'), 'utf-8');
        expect(releaseFilter, 'runtime PHP sessions must never enter a release package')
            .toContain('- /storage/sessions/*');
        expect(archiveVerifier, 'archive verification must reject leaked runtime sessions')
            .toContain('release contains runtime session data');
        // Both verifiers must reject a symlinked sessions dir / placeholder
        // (-d/-f follow symlinks, so a link could slip session data past the scan).
        const releaseBuilder = fs.readFileSync(path.join(ROOT, 'bin', 'build-release.sh'), 'utf-8');
        expect(archiveVerifier, 'archive verification must reject a symlinked storage/sessions')
            .toContain('-L "$package_dir/storage/sessions"');
        expect(releaseBuilder, 'release build must reject a symlinked storage/sessions')
            .toContain('-L "$package_dir/storage/sessions"');
        expect(archiveVerifier, 'archive verification must reject a symlinked .gitkeep placeholder')
            .toContain('-L "$package_dir/storage/sessions/.gitkeep"');
        expect(releaseBuilder, 'release build must reject a symlinked .gitkeep placeholder')
            .toContain('-L "$package_dir/storage/sessions/.gitkeep"');
        // The parent storage/ must be rejected too: -d/-f follow a symlinked
        // parent, which could redirect the whole scan outside the package.
        expect(archiveVerifier, 'archive verification must reject a symlinked parent storage/')
            .toContain('-L "$package_dir/storage"');
        expect(releaseBuilder, 'release build must reject a symlinked parent storage/')
            .toContain('-L "$package_dir/storage"');
    });

    // ── 3. Plugin ensureSchema() called from onActivate() ─────────────────────

    test('3. Plugins with CREATE TABLE call ensureSchema() from onActivate()', () => {
        const violations = [];
        const pluginsDir = path.join(ROOT, 'storage', 'plugins');

        for (const dir of fs.readdirSync(pluginsDir)) {
            const plugDir = path.join(pluginsDir, dir);
            if (!fs.statSync(plugDir).isDirectory()) continue;
            for (const f of fs.readdirSync(plugDir).filter(n => n.endsWith('.php'))) {
                const content = fs.readFileSync(path.join(plugDir, f), 'utf-8');
                if (!content.includes('CREATE TABLE')) continue;
                if (!content.includes('ensureSchema()')) {
                    violations.push(`${dir}/${f}: has CREATE TABLE but no ensureSchema()`);
                    continue;
                }
                // Extract onActivate() body and verify ensureSchema is called
                const activateBody = content.match(/function onActivate\(\)[^{]*\{([\s\S]*?)(?=\n\s+(?:public|private|protected)\s+function |\n}$)/m);
                if (!activateBody) {
                    violations.push(`${dir}/${f}: missing onActivate() method`);
                } else if (!activateBody[1].includes('ensureSchema')) {
                    violations.push(`${dir}/${f}: ensureSchema() not called from onActivate()`);
                }
            }
        }
        expect(violations, `Plugin schema rule violations:\n${violations.join('\n')}`).toHaveLength(0);
    });

    // ── 4. Plugin ensureSchema() called from onInstall() ──────────────────────

    test('4. Plugins with CREATE TABLE call ensureSchema() from onInstall()', () => {
        const violations = [];
        const pluginsDir = path.join(ROOT, 'storage', 'plugins');

        for (const dir of fs.readdirSync(pluginsDir)) {
            const plugDir = path.join(pluginsDir, dir);
            if (!fs.statSync(plugDir).isDirectory()) continue;
            for (const f of fs.readdirSync(plugDir).filter(n => n.endsWith('.php'))) {
                const content = fs.readFileSync(path.join(plugDir, f), 'utf-8');
                if (!content.includes('CREATE TABLE') || !content.includes('ensureSchema()')) continue;
                const installBody = content.match(/function onInstall\(\)[^{]*\{([\s\S]*?)(?=\n\s+(?:public|private|protected)\s+function |\n}$)/m);
                if (!installBody) {
                    violations.push(`${dir}/${f}: missing onInstall() method`);
                } else if (!installBody[1].includes('ensureSchema')) {
                    violations.push(`${dir}/${f}: ensureSchema() not called from onInstall()`);
                }
            }
        }
        expect(violations, `Plugin onInstall() schema rule violations:\n${violations.join('\n')}`).toHaveLength(0);
    });

    // ── 5. Soft-delete guard on libri table ───────────────────────────────────

    test('5. app/ PHP files querying FROM libri include deleted_at IS NULL', () => {
        // Match SELECT/JOIN data queries, not DDL like SHOW COLUMNS FROM libri
        const FROM_LIBRI = /\bSELECT\b[\s\S]{0,200}?\bFROM\s+`?libri`?\b(?!_)/i;
        const JOIN_LIBRI = /\b(?:LEFT\s+|INNER\s+|RIGHT\s+)?JOIN\s+`?libri`?\b(?!_)/i;
        const SOFT_DEL   = /deleted_at\s+IS\s+NULL/i;
        const violations = [];

        const phpFiles = [
            ...glob('app',             '.php', ['vendor']),
            ...glob('storage/plugins', '.php', ['vendor']),
        ];
        for (const file of phpFiles) {
            const content = fs.readFileSync(file, 'utf-8');
            const intentionalMigrationRead = content.includes('@include-soft-deleted');
            if ((FROM_LIBRI.test(content) || JOIN_LIBRI.test(content))
                && !SOFT_DEL.test(content)
                && !intentionalMigrationRead) {
                violations.push(path.relative(ROOT, file));
            }
        }
        expect(violations,
            `Files with SELECT/JOIN on libri table but missing deleted_at IS NULL guard:\n${violations.join('\n')}`
        ).toHaveLength(0);
    });

    // ── 6. No unescaped url() in HTML attributes ──────────────────────────────

    test('6. Views: url() in HTML attrs is wrapped with htmlspecialchars()', () => {
        const UNESCAPED = /(href|action|src)="<\?=?\s*url\(/;
        const violations = grepFiles('app/Views', UNESCAPED.source, '.php')
            .filter(h => !h.text.includes('htmlspecialchars'));
        expect(violations.map(h => `${h.file}:${h.line}: ${h.text}`),
            "Unescaped url() in HTML attribute — wrap with htmlspecialchars(url(...), ENT_QUOTES, 'UTF-8')"
        ).toHaveLength(0);
    });

    // ── 7. No dynamic Tailwind class construction ─────────────────────────────

    test('7. No dynamic Tailwind class construction (breaks JIT)', () => {
        const DYNAMIC = /'(bg|text|border|ring|from|to|fill)-'\s*\.\s*\$|"(bg|text|border|ring|from|to|fill)-"\s*\.\s*\$/;
        const violations = [
            ...grepFiles('app',             DYNAMIC.source, '.php'),
            ...grepFiles('storage/plugins', DYNAMIC.source, '.php'),
        ];
        expect(violations.map(h => `${h.file}:${h.line}: ${h.text}`),
            'Dynamic Tailwind classes will not be generated by JIT. Use full static class names in ternary expressions.'
        ).toHaveLength(0);
    });

    // ── 8. Route key integrity: route_path() keys exist in routes_it_IT.json ──

    test('8. All route_path() keys in views exist in routes JSON or RouteTranslator fallback', () => {
        // Valid keys come from two sources:
        // 1. locale/routes_it_IT.json (locale-aware routes)
        // 2. $fallbackRoutes in RouteTranslator.php (admin/language-neutral routes)
        const jsonKeys = new Set(
            Object.keys(JSON.parse(fs.readFileSync(path.join(ROOT, 'locale', 'routes_it_IT.json'), 'utf-8')))
        );

        const translatorSrc = fs.readFileSync(path.join(ROOT, 'app', 'Support', 'RouteTranslator.php'), 'utf-8');
        const fallbackMatch = translatorSrc.match(/\$fallbackRoutes\s*=\s*\[([\s\S]*?)\];/);
        if (fallbackMatch) {
            const FALLBACK_KEY = /'([^']+)'\s*=>/g;
            let m;
            while ((m = FALLBACK_KEY.exec(fallbackMatch[1])) !== null) jsonKeys.add(m[1]);
        }

        const used      = new Set();
        const ROUTE_KEY = /route_path\('([^']+)'\)/g;
        for (const file of glob('app/Views', '.php')) {
            const content = fs.readFileSync(file, 'utf-8');
            let m;
            while ((m = ROUTE_KEY.exec(content)) !== null) used.add(m[1]);
        }

        const missing = [...used].filter(k => !jsonKeys.has(k)).sort();
        expect(missing,
            `route_path() keys used in views but not defined in routes JSON or RouteTranslator fallback: ${missing.join(', ')}`
        ).toHaveLength(0);
    });

    // ── 9. Translation key parity: en_US ↔ de_DE ─────────────────────────────

    test('9. de_DE.json has same set of keys as en_US.json', () => {
        const enKeys = Object.keys(JSON.parse(fs.readFileSync(path.join(ROOT, 'locale', 'en_US.json'), 'utf-8'))).sort();
        const deKeys = Object.keys(JSON.parse(fs.readFileSync(path.join(ROOT, 'locale', 'de_DE.json'), 'utf-8'))).sort();

        const inEnOnly = enKeys.filter(k => !deKeys.includes(k));
        const inDeOnly = deKeys.filter(k => !enKeys.includes(k));

        expect(inEnOnly,
            `Keys in en_US.json but missing from de_DE.json (${inEnOnly.length}): ${inEnOnly.slice(0, 5).join(', ')}${inEnOnly.length > 5 ? '...' : ''}`
        ).toHaveLength(0);
        expect(inDeOnly,
            `Keys in de_DE.json but missing from en_US.json (${inDeOnly.length}): ${inDeOnly.slice(0, 5).join(', ')}${inDeOnly.length > 5 ? '...' : ''}`
        ).toHaveLength(0);
    });

    // ── 10. README API endpoints exist in PHP route registrations ─────────────

    test('10. API endpoints documented in README.md exist in PHP code', () => {
        const readme    = fs.readFileSync(path.join(ROOT, 'README.md'), 'utf-8');
        // Comments are stripped up front (string-aware) so a commented-out
        // route registration can never satisfy any of the checks below.
        const phpFiles = [
            ...glob('app',            '.php', ['vendor']),
            ...glob('storage/plugins', '.php'),
        ].map(f => stripPhpComments(fs.readFileSync(f, 'utf-8')));
        const phpSources = phpFiles.join('\n');

        const DOC_RE   = /`GET (\/(?:api|resync|oai|openurl|archives)[^\s`]+)/g;
        const violations = [];
        const normalizedRouteSources = stripRoutePlaceholders(phpSources);

        // Return only the lexical body of each /api/v1 group callback. Looking
        // for a group and a child route anywhere in the same file is too weak:
        // an unrelated top-level GET later in that file would be a false pass.
        const apiV1GroupBodies = source => {
            const bodies = [];
            const groupRe = /->group\(\s*(['"])\/api\/v1\1\s*,\s*function\b[^{]*\{/g;
            let groupMatch;
            while ((groupMatch = groupRe.exec(source)) !== null) {
                const open = groupRe.lastIndex - 1;
                let depth = 0;
                let quote = null;
                let escaped = false;
                let lineComment = false;
                let blockComment = false;
                for (let i = open; i < source.length; i++) {
                    const ch = source[i];
                    const next = source[i + 1] ?? '';
                    if (lineComment) {
                        if (ch === '\n') lineComment = false;
                        continue;
                    }
                    if (blockComment) {
                        if (ch === '*' && next === '/') { blockComment = false; i++; }
                        continue;
                    }
                    if (quote !== null) {
                        if (escaped) { escaped = false; continue; }
                        if (ch === '\\') { escaped = true; continue; }
                        if (ch === quote) quote = null;
                        continue;
                    }
                    if (ch === '/' && next === '/') { lineComment = true; i++; continue; }
                    if (ch === '#') { lineComment = true; continue; }
                    if (ch === '/' && next === '*') { blockComment = true; i++; continue; }
                    if (ch === "'" || ch === '"' || ch === '`') { quote = ch; continue; }
                    if (ch === '{') depth++;
                    if (ch === '}' && --depth === 0) {
                        bodies.push(source.slice(open + 1, i));
                        groupRe.lastIndex = i + 1;
                        break;
                    }
                }
            }
            return bodies;
        };
        const groupedGetExists = (source, child) => {
            const escapedChild = child.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const getRe = new RegExp(`->get\\(\\s*(['"])${escapedChild}\\1`);
            return apiV1GroupBodies(source).some(body => {
                const normalized = stripRoutePlaceholders(body);
                return getRe.test(normalized);
            });
        };
        const falsePositiveFixture = "$app->group('/api/v1', function ($g) {}); $app->get('/auth/registration-fields', $handler);";
        expect(groupedGetExists(falsePositiveFixture, '/auth/registration-fields'),
            'a top-level GET outside the /api/v1 callback must not satisfy the route check'
        ).toBe(false);
        // Self-test the normalization + comment stripping the checks rely on.
        expect(stripRoutePlaceholders("if ($enabled) {\n    $app->get('/api/v1/foo', $handler);\n}"),
            'placeholder normalization must never collapse a PHP block'
        ).toContain('/api/v1/foo');
        expect(stripRoutePlaceholders("'/books/{id:\\d+}/copies/{copyId}'"),
            'constrained and plain placeholders both collapse to {}'
        ).toBe("'/books/{}/copies/{}'");
        expect(stripPhpComments("// $app->get('/api/v1/ghost', $h);\n$app->get('/api/v1/real', $h); # tail\n/* $app->get('/api/v1/block', $h); */ $u = 'https://example.com/x';"),
            'commented-out routes are removed, real code and string URLs survive'
        ).toBe("\n$app->get('/api/v1/real', $h); \n $u = 'https://example.com/x';");

        let m;
        while ((m = DOC_RE.exec(readme)) !== null) {
            // Strip the query string + hash before matching against the PHP
            // route sources. README docs often append `?rft.isbn=…` to
            // illustrate query parameters, but routes are registered on the
            // path alone (e.g. $app->get('/openurl', …)). Also drop any
            // trailing slash and normalise `{name:regex}` placeholders to
            // `{}` to align with the PHP-side normalisation above.
            const pathOnly = m[1].split('?')[0].split('#')[0];
            const search = stripRoutePlaceholders(pathOnly.replace(/\/$/, ''));
            let found = normalizedRouteSources.includes(search);

            // Slim plugins commonly register `/api/v1` once with group(), then
            // declare child routes as `/auth/...`. Require the GET child literal
            // inside that exact group's callback so unrelated routes elsewhere
            // in the same PHP file cannot satisfy a documented API path.
            if (search.startsWith('/api/v1/')) {
                const child = search.slice('/api/v1'.length);
                const escapedSearch = search.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                const directGetRe = new RegExp(`->get\\(\\s*(['"])${escapedSearch}\\1`);
                found = phpFiles.some(source => {
                    const normalized = stripRoutePlaceholders(source);
                    return directGetRe.test(normalized) || groupedGetExists(source, child);
                });
            }
            if (!found) violations.push(m[1]);
        }
        expect(violations,
            `Endpoints documented in README but no matching route found in PHP:\n${violations.map(v => '  GET ' + v).join('\n')}`
        ).toHaveLength(0);
    });

    // ── 11. Autoloader phpstan-free ───────────────────────────────────────────

    test('11. vendor/composer/autoload_static.php has no phpstan references', () => {
        const autoloadPath = path.join(ROOT, 'vendor', 'composer', 'autoload_static.php');
        if (!fs.existsSync(autoloadPath)) return; // vendor/ not installed — skip

        const content = fs.readFileSync(autoloadPath, 'utf-8');
        // Case-sensitive on purpose: we target the lowercase dev-tool vendor
        // paths ('phpstan/phpstan/…') that leak when the autoloader is built
        // WITH dev deps. A case-insensitive match would false-positive on the
        // legitimate `Carbon\PHPStan\` macro-extension namespace that
        // nesbot/carbon ships in --no-dev builds. Do NOT make this /i.
        const count   = (content.match(/phpstan/g) ?? []).length;
        expect(count,
            `autoload_static.php contains ${count} phpstan reference(s). Fix: composer install --no-dev --optimize-autoloader`
        ).toBe(0);
    });

    // ── 12. Plugin.json "path" matches directory name ─────────────────────────

    test('12. plugin.json "path" field matches plugin directory name', () => {
        const violations = [];
        const pluginsDir = path.join(ROOT, 'storage', 'plugins');
        for (const dir of fs.readdirSync(pluginsDir)) {
            const jsonPath = path.join(pluginsDir, dir, 'plugin.json');
            if (!fs.existsSync(jsonPath)) continue;
            try {
                const meta = JSON.parse(fs.readFileSync(jsonPath, 'utf-8'));
                if (meta.path !== undefined && meta.path !== dir) {
                    violations.push(`${dir}: plugin.json path="${meta.path}" ≠ directory "${dir}"`);
                }
            } catch {
                violations.push(`${dir}/plugin.json: invalid JSON`);
            }
        }
        expect(violations, violations.join('\n')).toHaveLength(0);
    });

    // ── 13. Migrations use idempotent DDL patterns ────────────────────────────

    test('13. Each migrate_*.sql (≥ 0.5.0) uses idempotent DDL (IF NOT EXISTS or @sql conditional)', () => {
        // Migrations before 0.5.0 predate the idempotency requirement; new migrations must comply.
        const migrDir    = path.join(ROOT, 'installer', 'database', 'migrations');
        const violations = [];

        for (const f of fs.readdirSync(migrDir).filter(n => /^migrate_.*\.sql$/.test(n))) {
            const v = f.replace('migrate_', '').replace('.sql', '');
            if (!versionLte('0.5.0', v)) continue; // skip pre-0.5.0 legacy files

            // Strip SQL comments first: DDL keywords mentioned in prose
            // (e.g. a comment "no CREATE TABLE here") must not trip the
            // substring check. Only real, uncommented DDL counts.
            const stripped = fs.readFileSync(path.join(migrDir, f), 'utf-8')
                .replace(/\/\*[\s\S]*?\*\//g, ' ')  // block comments
                .replace(/^\s*--.*$/gm, ' ');       // line comments
            const upper = stripped.toUpperCase();
            const hasDDL = upper.includes('ALTER TABLE') || upper.includes('CREATE TABLE');
            const isIdempotent = upper.includes('IF NOT EXISTS')
                || upper.includes('SET @SQL')
                || upper.includes('SET @S ')
                || upper.includes('INFORMATION_SCHEMA')
                || upper.includes('ON DUPLICATE KEY');
            if (hasDDL && !isIdempotent) {
                violations.push(`${f}: has DDL without idempotency guard (use IF NOT EXISTS or SET @sql=IF(...))`);
            }
        }
        expect(violations, violations.join('\n')).toHaveLength(0);
    });

    // ── 14. All plugin.json files have required fields ────────────────────────

    test('14. All plugin.json files have required fields (name, display_name, version, main_file)', () => {
        const REQUIRED = ['name', 'display_name', 'version', 'main_file', 'requires_php', 'requires_app'];
        const violations = [];
        const pluginsDir = path.join(ROOT, 'storage', 'plugins');

        for (const dir of fs.readdirSync(pluginsDir)) {
            if (dir.startsWith('.')) continue;
            const jsonPath = path.join(pluginsDir, dir, 'plugin.json');
            if (!fs.existsSync(jsonPath)) {
                violations.push(`${dir}: missing plugin.json`);
                continue;
            }
            let meta;
            try { meta = JSON.parse(fs.readFileSync(jsonPath, 'utf-8')); }
            catch { violations.push(`${dir}/plugin.json: invalid JSON`); continue; }

            for (const field of REQUIRED) {
                if (meta[field] === undefined || meta[field] === null || meta[field] === '') {
                    violations.push(`${dir}/plugin.json: missing required field "${field}"`);
                }
            }
        }
        expect(violations, violations.join('\n')).toHaveLength(0);
    });

    // ── 15. schema.sql ENUM correctness: archival_unit (not archive_unit) ─────

    test("15. schema.sql: oai_deleted_records.entity_type has 'archival_unit' (not 'archive_unit')", () => {
        const schema = fs.readFileSync(path.join(ROOT, 'installer', 'database', 'schema.sql'), 'utf-8');
        const colMatch = schema.match(/`entity_type`\s+enum\([^)]+\)/i);
        expect(colMatch, 'entity_type column not found in schema.sql').not.toBeNull();

        const colDef = colMatch[0];
        expect(colDef, `entity_type ENUM missing 'archival_unit' — got: ${colDef}`)
            .toContain("'archival_unit'");
        expect(colDef, `entity_type ENUM has old typo 'archive_unit' — got: ${colDef}`)
            .not.toContain("'archive_unit'");
    });

});
