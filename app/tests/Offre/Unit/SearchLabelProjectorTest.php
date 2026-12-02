<?php

declare(strict_types=1);

namespace App\Tests\Offre\Unit;

use App\Offre\Service\SearchLabelProjector;
use PHPUnit\Framework\TestCase;

final class SearchLabelProjectorTest extends TestCase
{
    public function testJoinsAllLanguagesWithASpace(): void
    {
        self::assertSame('Entrée adulte Adult entry', (new SearchLabelProjector())->project(['fr' => 'Entrée adulte', 'en' => 'Adult entry']));
    }

    public function testEmptyLabelGivesNull(): void
    {
        self::assertNull((new SearchLabelProjector())->project([]));
    }

    public function testTruncatesAt512Characters(): void
    {
        $result = (new SearchLabelProjector())->project(['fr' => str_repeat('é', 600)]);

        self::assertNotNull($result);
        self::assertSame(512, mb_strlen($result));
    }
}
