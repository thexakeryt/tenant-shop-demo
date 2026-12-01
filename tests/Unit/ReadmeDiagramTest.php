<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\OrderState;
use App\Domain\PaymentState;
use PHPUnit\Framework\TestCase;

/** The Mermaid state diagrams in README.md must show exactly the transitions of the enum NEXT maps. */
class ReadmeDiagramTest extends TestCase
{
    public function test_readme_state_diagrams_match_the_next_maps(): void
    {
        $readme = (string) file_get_contents(__DIR__.'/../../README.md');
        preg_match_all('/```mermaid\s+stateDiagram-v2(.*?)```/s', $readme, $blocks);
        $this->assertCount(2, $blocks[1], 'expected one diagram for OrderState and one for PaymentState');

        foreach ([OrderState::class, PaymentState::class] as $i => $enum) {
            preg_match_all('/^\s*([a-z]+) --> ([a-z]+)/m', $blocks[1][$i], $edges, PREG_SET_ORDER);
            $drawn = array_map(fn (array $edge) => "{$edge[1]} -> {$edge[2]}", $edges);
            $expected = [];
            foreach ($enum::NEXT as $from => $targets) {
                foreach ($targets as $to) {
                    $expected[] = "{$from} -> {$to}";
                }
            }
            sort($drawn);
            sort($expected);
            $this->assertSame($expected, $drawn, "README diagram for {$enum} is out of date");
        }
    }
}
