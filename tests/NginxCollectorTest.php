<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\collectors\NginxCollector;
use vaersaagod\parrot\collectors\SiteCollector;

/**
 * The nginx configuration, from Forge's two layouts (see
 * tests/fixtures/README.md) and from small hand-written ones in a fake
 * filesystem root.
 */
class NginxCollectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/parrot-test-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rw ' . escapeshellarg($this->root) . '; rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * Forge's newer layout: the site's file only has the server block's
     * shell, and includes forge-conf/{id}/site.conf.
     */
    public function testReadsForgesNewerLayoutInTheOrderNginxDoes(): void
    {
        $collector = new NginxCollector(__DIR__ . '/fixtures/nginx/forge-new');
        $section = $collector->collect();

        $this->assertSame([], $collector->getErrors());
        $this->assertSame([
            '/etc/nginx/nginx.conf',
            '/etc/nginx/mime.types',
            '/etc/nginx/conf.d/uploads.conf',
            '/etc/nginx/sites-enabled/000-catch-all',
            '/etc/nginx/sites-enabled/www.example.no',
            '/etc/nginx/forge-conf/1234567/www.example.no/before/redirect.conf',
            '/etc/nginx/forge-conf/1234567/site.conf',
            '/etc/nginx/fastcgi_params',
        ], array_column($section['files'], 'path'));
        $this->assertStringStartsWith('if ($args ~* "(\[|%5B)attribute(\]|%5D)") {', $section['files'][6]['contents']);
        $this->assertSame(64, strlen($section['hash']));
    }

    /**
     * Forge's older layout: the whole server block in the site's file, with
     * forge-conf/{domain}/ folders.
     */
    public function testReadsForgesOlderLayout(): void
    {
        $collector = new NginxCollector(__DIR__ . '/fixtures/nginx/forge-old');

        $this->assertSame([
            '/etc/nginx/nginx.conf',
            '/etc/nginx/mime.types',
            '/etc/nginx/conf.d/uploads.conf',
            '/etc/nginx/sites-enabled/000-catch-all',
            '/etc/nginx/sites-enabled/example.no',
            '/etc/nginx/forge-conf/example.no/before/ssl_redirect.conf',
            '/etc/nginx/forge-conf/example.no/server/attribute.conf',
            '/etc/nginx/fastcgi_params',
        ], array_column($collector->collect()['files'], 'path'));
        $this->assertSame([], $collector->getErrors());
    }

    public function testFindsTheSitesConfigAndPhpFpmThroughItsIncludes(): void
    {
        $new = (new NginxCollector(__DIR__ . '/fixtures/nginx/forge-new'))->files();
        $old = (new NginxCollector(__DIR__ . '/fixtures/nginx/forge-old'))->files();

        $this->assertSame('/etc/nginx/sites-enabled/www.example.no', SiteCollector::findNginxConfig($new, '/home/forge/www.example.no'));
        $this->assertSame(['socket' => '/var/run/php/php8.4-fpm.sock', 'version' => '8.4'], SiteCollector::findFpm($new, '/home/forge/www.example.no'));
        $this->assertSame('/etc/nginx/sites-enabled/example.no', SiteCollector::findNginxConfig($old, '/home/forge/example.no'));
        $this->assertSame(['socket' => '/var/run/php/php8.2-fpm.sock', 'version' => '8.2'], SiteCollector::findFpm($old, '/home/forge/example.no'));
        $this->assertNull(SiteCollector::findNginxConfig($new, '/home/forge/other.no'));
    }

    public function testFillsInASitesIncludes(): void
    {
        $files = (new NginxCollector(__DIR__ . '/fixtures/nginx/forge-new'))->files();
        $expanded = NginxCollector::expand($files, '/etc/nginx/sites-enabled/www.example.no');

        $this->assertStringContainsString(
            "    include forge-conf/1234567/site.conf;\n"
            . "    # --- /etc/nginx/forge-conf/1234567/site.conf\n"
            . "    if (\$args ~* \"(\\[|%5B)attribute(\\]|%5D)\") {\n"
            . "        return 403;\n"
            . "    }\n",
            $expanded,
        );
        // Includes inside includes, indented with them
        $this->assertStringContainsString("        include fastcgi_params;\n        # --- /etc/nginx/fastcgi_params\n", $expanded);
        $this->assertStringContainsString("    # --- end of /etc/nginx/forge-conf/1234567/site.conf\n}", $expanded);
        $this->assertStringContainsString("# --- /etc/nginx/forge-conf/1234567/www.example.no/before/redirect.conf\nserver {", $expanded);
        // An include that matches nothing adds nothing
        $this->assertStringContainsString("include forge-conf/1234567/before/*;\ninclude forge-conf/1234567/www.example.no/before/*;", $expanded);
    }

    public function testListsIncludesAsWrittenButNotInComments(): void
    {
        $config = <<<'NGINX'
            include mime.types;
            # include disabled.conf;
            http { include "/etc/nginx/conf.d/*.conf"; server_name "a#b"; include 'snippets/x.conf'; } # include y;
            fastcgi_include nope;
            NGINX;

        $this->assertSame(['mime.types', '/etc/nginx/conf.d/*.conf', 'snippets/x.conf'], NginxCollector::includes($config));
    }

    public function testKeepsTheIncludedPathOfASymlinkedSite(): void
    {
        $this->put('/etc/nginx/nginx.conf', "http { include sites-enabled/*; }\n");
        $this->put('/etc/nginx/sites-available/example.no', "server { root /home/forge/example.no/web; }\n");
        mkdir($this->root . '/etc/nginx/sites-enabled');
        symlink('../sites-available/example.no', $this->root . '/etc/nginx/sites-enabled/example.no');

        $this->assertSame(
            ['/etc/nginx/nginx.conf', '/etc/nginx/sites-enabled/example.no'],
            array_keys((new NginxCollector($this->root))->files()),
        );
    }

    public function testStopsAtAnIncludeLoop(): void
    {
        $this->put('/etc/nginx/nginx.conf', "include a.conf;\n");
        $this->put('/etc/nginx/a.conf', "include b.conf;\n");
        $this->put('/etc/nginx/b.conf', "include a.conf;\n");

        $collector = new NginxCollector($this->root);
        $files = $collector->files();

        $this->assertSame(['/etc/nginx/nginx.conf', '/etc/nginx/a.conf', '/etc/nginx/b.conf'], array_keys($files));
        $this->assertSame([], $collector->getErrors());
        // Filling in stops too
        $this->assertSame(NginxCollector::MAX_DEPTH, substr_count(NginxCollector::expand($files, '/etc/nginx/nginx.conf'), '# --- end of'));
    }

    public function testNeverReadsOutsideTheConfigFolderOrTheCertificates(): void
    {
        $this->put('/etc/nginx/nginx.conf', "include /etc/passwd;\ninclude ssl/*;\ninclude /etc/nginx/ssl/example.no/server.key;\ninclude linked.conf;\n");
        $this->put('/etc/passwd', "root:x:0:0\n");
        $this->put('/etc/nginx/ssl/example.no/server.key', "not a key\n");
        symlink($this->root . '/etc/passwd', $this->root . '/etc/nginx/linked.conf');

        $collector = new NginxCollector($this->root);

        $this->assertSame(['/etc/nginx/nginx.conf'], array_keys($collector->files()));
        $this->assertSame([
            ['collector' => 'server.nginx', 'message' => 'Did not read /etc/passwd: it\'s outside /etc/nginx.'],
            ['collector' => 'server.nginx', 'message' => 'Did not read /etc/nginx/linked.conf: it\'s outside /etc/nginx.'],
        ], $collector->getErrors());
    }

    public function testHidesSecrets(): void
    {
        $config = <<<'NGINX'
            proxy_set_header Authorization "Basic dXNlcjpwYXNz";
            proxy_set_header X-Api-Key abc123;
            proxy_set_header Authorization $http_authorization;
            proxy_set_header Host $host;
            location / { fastcgi_param DB_PASSWORD "s3cret"; fastcgi_param APP_ENV production; }
            location /a { return 403; } fastcgi_param APP_KEY base64:abc; proxy_set_header Cookie "session=abc";
            set $cache_key "$scheme$host${request_uri}";
            proxy_set_header Authorization "Bearer $token";
            proxy_set_header X-Token "$a!@#%";
            set $api_token 'xyz';
            secure_link_md5 "$secure_link_expires$uri mysecret";
            proxy_pass https://deploy:hunter2@backend.example.no/;
            return 301 https://www.example.no$request_uri;
            NGINX;

        $this->assertSame(<<<'NGINX'
            proxy_set_header Authorization (hidden);
            proxy_set_header X-Api-Key (hidden);
            proxy_set_header Authorization $http_authorization;
            proxy_set_header Host $host;
            location / { fastcgi_param DB_PASSWORD (hidden); fastcgi_param APP_ENV production; }
            location /a { return 403; } fastcgi_param APP_KEY (hidden); proxy_set_header Cookie (hidden);
            set $cache_key "$scheme$host${request_uri}";
            proxy_set_header Authorization (hidden);
            proxy_set_header X-Token (hidden);
            set $api_token (hidden);
            secure_link_md5 (hidden);
            proxy_pass https://(hidden)@backend.example.no/;
            return 301 https://www.example.no$request_uri;
            NGINX, NginxCollector::redact($config));
    }

    public function testSendsTheFilesRedacted(): void
    {
        $this->put('/etc/nginx/nginx.conf', "proxy_set_header X-Api-Key abc123;\n");

        $this->assertSame(
            [['path' => '/etc/nginx/nginx.conf', 'contents' => "proxy_set_header X-Api-Key (hidden);\n"]],
            (new NginxCollector($this->root))->collect()['files'],
        );
    }

    public function testReportsTheRestWhenAFileCannotBeRead(): void
    {
        $this->put('/etc/nginx/nginx.conf', "include conf.d/*.conf;\n");
        $this->put('/etc/nginx/conf.d/a.conf', "gzip on;\n");
        $this->put('/etc/nginx/conf.d/b.conf', "gzip off;\n");
        chmod($this->root . '/etc/nginx/conf.d/a.conf', 0);

        $collector = new NginxCollector($this->root);

        $this->assertSame(['/etc/nginx/nginx.conf', '/etc/nginx/conf.d/b.conf'], array_column($collector->collect()['files'], 'path'));
        $this->assertSame([['collector' => 'server.nginx', 'message' => 'Could not read /etc/nginx/conf.d/a.conf.']], $collector->getErrors());
    }

    public function testIsEmptyWithoutNginx(): void
    {
        $collector = new NginxCollector($this->root);

        $this->assertSame([], $collector->collect()['files']);
        $this->assertSame([], $collector->getErrors());
    }

    public function testLeavesOutFilesOverTheLimits(): void
    {
        $this->put('/etc/nginx/nginx.conf', "include maps/*;\ninclude many/*;\n");
        $this->put('/etc/nginx/maps/1-huge.map', str_repeat('a', NginxCollector::MAX_FILE_BYTES + 1));

        foreach (['2', '3', '4'] as $name) {
            $this->put("/etc/nginx/maps/$name.map", str_repeat('b', 900000));
        }

        for ($i = 0; $i < NginxCollector::MAX_FILES; $i++) {
            $this->put(sprintf('/etc/nginx/many/%03d.conf', $i), "gzip on;\n");
        }

        $collector = new NginxCollector($this->root);
        $files = $collector->files();

        $this->assertCount(NginxCollector::MAX_FILES, $files);
        $this->assertArrayHasKey('/etc/nginx/maps/3.map', $files);
        $this->assertArrayNotHasKey('/etc/nginx/maps/4.map', $files);
        $this->assertSame([
            ['collector' => 'server.nginx', 'message' => 'Left out /etc/nginx/maps/1-huge.map: it\'s larger than 1 MB.'],
            ['collector' => 'server.nginx', 'message' => 'Left out /etc/nginx/maps/4.map: the configuration is larger than 2 MB in all.'],
            ['collector' => 'server.nginx', 'message' => 'Left out 3 files: only the first 500 are collected.'],
        ], $collector->getErrors());
    }

    public function testHashChangesWithTheConfiguration(): void
    {
        $this->put('/etc/nginx/nginx.conf', "gzip on;\n");
        $before = (new NginxCollector($this->root))->collect()['hash'];

        $this->assertSame($before, (new NginxCollector($this->root))->collect()['hash']);

        $this->put('/etc/nginx/nginx.conf', "gzip off;\n");

        $this->assertNotSame($before, (new NginxCollector($this->root))->collect()['hash']);
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($this->root . $path))) {
            mkdir(dirname($this->root . $path), 0777, true);
        }

        file_put_contents($this->root . $path, $contents);
    }
}
