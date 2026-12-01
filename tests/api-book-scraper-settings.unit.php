<?php
declare(strict_types=1);
/**
 * Exercise scraper settings against disposable MySQL tables, including legacy
 * HTTP URLs, and the scrape.* hook rows an enable/disable cycle leaves behind:
 * disabling must remove them, and a stale row from an older install must not
 * widen the ISBN gate.
 */
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/storage/plugins/api-book-scraper/ApiBookScraperPlugin.php';
final class ScraperSettingsDb extends mysqli
{
    public string $prefix;
    // plugin_hooks MUST be mapped: registerHooks()/deleteHooks() write to it
    // on every save, and the real table must never be touched by this test.
    public array $tables=['plugin_settings','plugin_hooks'];
    public function mapped(string $sql): string {
        foreach($this->tables as $name) { $sql=preg_replace('/\b'.preg_quote($name,'/').'\b/',$this->prefix.$name,$sql); }
        return $sql;
    }
    public function query(string $query,int $result_mode=MYSQLI_STORE_RESULT): mysqli_result|bool { return parent::query($this->mapped($query),$result_mode); }
    public function prepare(string $query): mysqli_stmt|false { return parent::prepare($this->mapped($query)); }
}
$root=dirname(__DIR__); $env=Dotenv\Dotenv::parse(file_get_contents($root.'/.env'));
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new ScraperSettingsDb($env['DB_HOST']??'localhost',getenv('E2E_DB_USER')?:$env['DB_USER'],getenv('E2E_DB_PASS')?:($env['DB_PASS']??$env['DB_PASSWORD']),getenv('E2E_DB_NAME')?:$env['DB_NAME'],(int)($env['DB_PORT']??3306),getenv('E2E_DB_SOCKET')?:($env['DB_SOCKET']??null));
$db->prefix='zzscraper_'.bin2hex(random_bytes(3)).'_'; $db->set_charset('utf8mb4');

try {
    $db->query('CREATE TABLE plugin_hooks (id INT AUTO_INCREMENT PRIMARY KEY, plugin_id INT, hook_name VARCHAR(100), callback_class VARCHAR(255), callback_method VARCHAR(100), priority INT, is_active TINYINT, created_at DATETIME) ENGINE=InnoDB');
    $db->query('CREATE TABLE plugin_settings (plugin_id INT, setting_key VARCHAR(100), setting_value TEXT, autoload TINYINT, UNIQUE KEY(plugin_id,setting_key)) ENGINE=InnoDB');
    $db->query("INSERT INTO plugin_settings VALUES (1,'api_endpoint','http://example.test/api',1),(1,'enabled','1',1)");
    $plugin=new ApiBookScraperPlugin();
    foreach(['db'=>$db,'pluginId'=>1,'apiEndpoint'=>'http://example.test/api','apiKey'=>'test-key','enabled'=>true] as $key=>$value) {
        (new ReflectionProperty($plugin,$key))->setValue($plugin,$value);
    }
    // Match both callers: modal posts '0', dedicated settings page posts false.
    foreach(['0',false] as $disabled) {
        if (!$plugin->saveSettings(['api_endpoint'=>'http://example.test/api','enabled'=>$disabled])) throw new RuntimeException('Disable failed');
        $stored=$db->query("SELECT setting_value FROM plugin_settings WHERE setting_key='enabled'")->fetch_row()[0];
        if ((bool)$stored) throw new RuntimeException('Disabled state was not persisted');
        echo "PASS disable legacy HTTP endpoint through form payload\n";
    }
    foreach([
        ['api_endpoint'=>'http://example.test/api','enabled'=>'1'],
        ['api_endpoint'=>'http://other.test/api','enabled'=>'0'],
        ['api_endpoint'=>'invalid','enabled'=>false],
    ] as $settings) {
        try { $plugin->saveSettings($settings); throw new RuntimeException('Invalid endpoint accepted'); }
        catch (InvalidArgumentException $e) { echo "PASS reject enabling HTTP or changing to an invalid endpoint\n"; }
    }
    if (!$plugin->saveSettings(['api_endpoint'=>'https://example.test/api','enabled'=>'0'])) throw new RuntimeException('HTTPS migration failed');
    $stored=$db->query("SELECT setting_value FROM plugin_settings WHERE setting_key='api_endpoint'")->fetch_row()[0];
    if ($stored!=='https://example.test/api') throw new RuntimeException('HTTPS endpoint was not persisted');
    echo "PASS replace legacy endpoint with HTTPS while disabled\n";

    // --- scrape.* hooks follow the enabled state ---------------------------
    $hookRows=static fn(): array => array_column($db->query("SELECT hook_name FROM plugin_hooks WHERE plugin_id=1 ORDER BY hook_name")->fetch_all(MYSQLI_ASSOC),'hook_name');
    $expectedHooks=['scrape.fetch.custom','scrape.isbn.validate','scrape.sources'];
    $upc='036000291452'; // checksum-valid UPC-A, not an ISBN
    $isbn='9788804668237';

    if (!$plugin->saveSettings(['api_endpoint'=>'https://example.test/api','enabled'=>'1'])) throw new RuntimeException('Enable failed');
    if ($hookRows()!==$expectedHooks) throw new RuntimeException('Enable did not register the 3 hooks: '.json_encode($hookRows()));
    if ($plugin->validateIsbn(false,$upc)!==true) throw new RuntimeException('Enabled plugin does not widen the gate to a valid UPC');
    echo "PASS enabling registers the scrape.* hooks and accepts a UPC\n";

    if (!$plugin->saveSettings(['api_endpoint'=>'https://example.test/api','enabled'=>'1'])) throw new RuntimeException('Second enable failed');
    if ($hookRows()!==$expectedHooks) throw new RuntimeException('Second enable duplicated hooks: '.json_encode($hookRows()));
    echo "PASS a second enabled save keeps exactly 3 hooks\n";

    try { $plugin->saveSettings(['api_endpoint'=>'not-a-url','enabled'=>'1']); throw new RuntimeException('Invalid endpoint accepted'); }
    catch (InvalidArgumentException $e) {}
    if ($hookRows()!==$expectedHooks) throw new RuntimeException('A rejected save touched the hooks: '.json_encode($hookRows()));
    echo "PASS a rejected save leaves the registered hooks intact\n";

    if (!$plugin->saveSettings(['api_endpoint'=>'https://example.test/api','enabled'=>'0'])) throw new RuntimeException('Disable failed');
    if ($hookRows()!==[]) throw new RuntimeException('Disabling left hooks behind: '.json_encode($hookRows()));
    if ($plugin->validateIsbn(false,$upc)!==false) throw new RuntimeException('Disabled plugin still widens the gate');
    echo "PASS disabling removes the hooks and stops widening the ISBN gate\n";

    // An install disabled before the fix still holds the three rows.
    foreach($expectedHooks as $h) {
        $db->query("INSERT INTO plugin_hooks (plugin_id,hook_name,callback_class,callback_method,priority,is_active,created_at) VALUES (1,'".$h."','ApiBookScraperPlugin','validateIsbn',2,1,NOW())");
    }
    $fresh=new ApiBookScraperPlugin();
    (new ReflectionProperty($fresh,'db'))->setValue($fresh,$db);
    $fresh->setPluginId(1); // loads the persisted (disabled) settings
    if ($fresh->validateIsbn(false,$upc)!==false) throw new RuntimeException('Stale hook row widens the gate on a disabled install');
    if ($fresh->validateIsbn(true,$isbn)!==true) throw new RuntimeException('The core verdict was downgraded');
    echo "PASS a stale validate hook on a disabled install keeps the core verdict\n";

    $db->query('DELETE FROM plugin_hooks');
    if (!$plugin->saveSettings(['api_endpoint'=>'https://example.test/api','enabled'=>'1'])) throw new RuntimeException('Re-enable failed');
    if ($hookRows()!==$expectedHooks) throw new RuntimeException('Re-enable did not restore the hooks: '.json_encode($hookRows()));
    echo "PASS re-enabling registers the hooks again\n";
} finally {
    $db->query('DROP TABLE IF EXISTS plugin_hooks');
    $db->query('DROP TABLE IF EXISTS plugin_settings');
    $db->close();
}
