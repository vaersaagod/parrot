<?php

namespace vaersaagod\parrot\tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use vaersaagod\parrot\collectors\Collector;

/**
 * Collector::hideSecrets(), which the crontab and Supervisor collectors send
 * their files through.
 */
class CollectorTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function secrets(): array
    {
        return [
            'an environment line' => ['DB_PASSWORD=abc', 'DB_PASSWORD=(hidden)'],
            'an environment line with spaces' => ['SECRET_KEY = abc def ', 'SECRET_KEY = (hidden) '],
            'an ini setting, quoted' => ['password = "abc"', 'password = "(hidden)"'],
            'a variable before a command' => [
                '* * * * * forge API_TOKEN=abc php8.3 craft sync/run',
                '* * * * * forge API_TOKEN=(hidden) php8.3 craft sync/run',
            ],
            'Supervisor\'s environment' => [
                'environment=APP_KEY="base64:abc==",APP_ENV="production",REDIS_PASSWORD=r3d,is,HOME="/home/forge"',
                'environment=APP_KEY="(hidden)",APP_ENV="production",REDIS_PASSWORD=(hidden),HOME="/home/forge"',
            ],
            'an unquoted key with base64 padding' => ['* * * * * forge APP_KEY=base64:abc== php x', '* * * * * forge APP_KEY=(hidden) php x'],
            'query parameters' => [
                'curl https://ping.example.no/check?token=abc&site=www&api_key=def',
                'curl https://ping.example.no/check?token=(hidden)&site=www&api_key=(hidden)',
            ],
            'an option with =' => ['craft sync/run --password=abc --verbose', 'craft sync/run --password=(hidden) --verbose'],
            'an option with a space' => ['artisan horizon --api-key abc --tries=3', 'artisan horizon --api-key (hidden) --tries=3'],
            'an option, quoted' => ["run --token 'a b' --secret=\"c d\"", "run --token '(hidden)' --secret=\"(hidden)\""],
            'an option whose value starts with a dash' => ['run --password=-abc', 'run --password=(hidden)'],
            'a header' => [
                'curl -fsS -H "Authorization: Bearer abc" --header=\'X-Api-Key: def\' https://example.no',
                'curl -fsS -H "Authorization: (hidden)" --header=\'X-Api-Key: (hidden)\' https://example.no',
            ],
            'curl\'s user and password' => ['curl -u deploy:hunter2 https://example.no', 'curl -u (hidden) https://example.no'],
            'mysqldump\'s password' => [
                '0 3 * * * forge /usr/bin/mysqldump -uforge -pS3cret example | gzip > /backups/example.sql.gz',
                '0 3 * * * forge /usr/bin/mysqldump -uforge -p(hidden) example | gzip > /backups/example.sql.gz',
            ],
            'mysql\'s quoted password' => ['mysql -u forge -p"a b" -e "SELECT 1"', 'mysql -u forge -p"(hidden)" -e "SELECT 1"'],
            'a password in a URL' => [
                'curl https://deploy:hunter2@ping.example.no/',
                'curl https://(hidden)@ping.example.no/',
            ],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function noSecrets(): array
    {
        return [
            'MAILTO, PATH and SHELL' => ["MAILTO=dev@example.no\nPATH=/usr/local/bin:/usr/bin:/bin\nSHELL=/bin/bash"],
            'empty values' => ["DB_PASSWORD=\nAPI_TOKEN=\"\"\n--password= x"],
            'values made only of variables' => ['* * * * * forge TOKEN="${TOKEN}" run --password=$DB_PASSWORD --api-key "$API_KEY"'],
            'Supervisor\'s expansions' => ["environment=TOKEN=\"%(ENV_TOKEN)s\"\nprocess_name=%(program_name)s_%(process_num)02d"],
            'Supervisor\'s settings' => ["autostart=true\nautorestart=true\nstartsecs=1\nstopwaitsecs=3600\nuser=forge"],
            'other options' => ['php8.3 craft queue/listen --verbose --tries=3 --no-interaction'],
            'a negated flag before an argument' => ['run --no-auth example.no'],
            'an option followed by another option' => ['run --token --verbose'],
            'other headers' => ['curl -H "Accept: application/json" https://example.no'],
            'sudo\'s user' => ['sudo -u forge php8.3 craft'],
            '-p in other commands' => ['mkdir -p /home/forge/backups && mysql -p example'],
            'URLs without a password' => ['curl https://ping.example.no/check?site=www'],
        ];
    }

    #[DataProvider('secrets')]
    public function testHidesSecrets(string $text, string $expected): void
    {
        $this->assertSame($expected, Collector::hideSecrets($text));
    }

    #[DataProvider('noSecrets')]
    public function testLeavesTheRestAsWritten(string $text): void
    {
        $this->assertSame($text, Collector::hideSecrets($text));
    }

    public function testHidingTwiceChangesNothing(): void
    {
        $once = Collector::hideSecrets('API_TOKEN=abc curl -H "Authorization: Bearer x" --password=y https://a:b@c.no/?token=z');

        $this->assertSame($once, Collector::hideSecrets($once));
    }
}
