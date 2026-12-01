<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Guardrails for AGENTS.md: the invariants hold only if the code that may break them lives
 * in one place. These tests scan app/ so a change (human or AI agent) that writes stock or
 * order state somewhere else fails CI instead of silently passing review.
 */
class ArchitectureTest extends TestCase
{
    private const WRITE_CALL = '(?:update|create|fill|forceFill|insert|upsert|updateOrCreate|firstOrCreate)\(\s*\[[^\]]*';

    public const STOCK_WRITE = '/'.self::WRITE_CALL.'[\'"]stock[\'"]\s*=>|(?:increment|decrement)\(\s*[\'"]stock[\'"]|->stock\s*=(?![=>])/';

    public const STATE_WRITE = '/'.self::WRITE_CALL.'[\'"](?:payment_)?state[\'"]\s*=>|->(?:payment_)?state\s*=(?![=>])/';

    public const RAW_TABLE = '/DB::(?:connection\([^)]*\)->)?table\(/';

    public static function rules(): array
    {
        return [
            'stock is written only by StockLedger' => [self::STOCK_WRITE, 'app/', ['app/Services/StockLedger.php']],
            'order state is written only by OrderWorkflow' => [self::STATE_WRITE, 'app/', ['app/Services/OrderWorkflow.php']],
            'controllers never query tables directly' => [self::RAW_TABLE, 'app/Http/Controllers/', []],
        ];
    }

    /** @param list<string> $owners */
    #[DataProvider('rules')]
    public function test_rule(string $pattern, string $scope, array $owners): void
    {
        $offenders = array_keys(array_filter(self::sources($scope),
            fn (string $code, string $file) => ! in_array($file, $owners, true) && preg_match($pattern, $code) === 1, ARRAY_FILTER_USE_BOTH));

        $this->assertSame([], $offenders);
    }

    public function test_the_patterns_catch_known_violations_and_ignore_reads(): void
    {
        foreach (["\$v->update(['name' => 'x', 'stock' => 0]);", "\$v->increment('stock', 2);", '$v->stock = 3;'] as $bad) {
            $this->assertMatchesRegularExpression(self::STOCK_WRITE, $bad);
        }
        foreach (["\$o->update(['state' => 'shipped']);", "Order::create(['payment_state' => 'paid']);", '$o->payment_state = $x;'] as $bad) {
            $this->assertMatchesRegularExpression(self::STATE_WRITE, $bad);
        }
        foreach (["DB::table('orders')", "DB::connection('tenant')->table('variants')"] as $bad) {
            $this->assertMatchesRegularExpression(self::RAW_TABLE, $bad);
        }
        foreach (['if ($v->stock === 0)', "['stock' => 'integer']", '$o->stock_held = true;', "->where('state', 'placed')"] as $ok) {
            $this->assertDoesNotMatchRegularExpression(self::STOCK_WRITE, $ok);
            $this->assertDoesNotMatchRegularExpression(self::STATE_WRITE, $ok);
        }
    }

    public function test_every_app_file_declares_strict_types(): void
    {
        $missing = [];
        foreach (self::sources('app/') as $file => $code) {
            $tokens = array_values(array_filter(token_get_all($code), fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)));
            $declares = ($tokens[0][0] ?? null) === T_DECLARE && ($tokens[2][1] ?? null) === 'strict_types' && ($tokens[4][1] ?? null) === '1';
            $declares || $missing[] = $file;
        }

        $this->assertSame([], $missing);
    }

    public function test_tenant_models_use_the_tenant_connection_and_central_ones_do_not(): void
    {
        foreach (self::sources('app/Models/') as $file => $code) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, 4));
            $model = new $class;
            $this->assertInstanceOf(Model::class, $model);
            $expected = str_starts_with($file, 'app/Models/Tenant/') ? 'tenant' : null;
            $this->assertSame($expected, $model->getConnectionName(), $class);
        }
    }

    /** @return array<string, string> relative path => source */
    private static function sources(string $dir): array
    {
        $root = dirname(__DIR__, 2).'/';
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$dir)) as $f) {
            if ($f->getExtension() === 'php') {
                $files[substr($f->getPathname(), strlen($root))] = (string) file_get_contents($f->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
