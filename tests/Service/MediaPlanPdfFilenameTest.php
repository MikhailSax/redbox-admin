<?php

namespace App\Tests\Service;

use App\Entity\MediaPlan;
use App\Service\MediaPlanPdf;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;

class MediaPlanPdfFilenameTest extends KernelTestCase
{
    public function testTitleWithSlashesGivesAValidDownloadName(): void
    {
        $pdf = static::getContainer()->get(MediaPlanPdf::class);
        $plan = (new MediaPlan())->setTitle("Щиты 1/2 \\ лето\tюг");

        self::assertSame('Медиаплан — Щиты 1-2 - лето юг.pdf', $pdf->filename($plan));
        // the header the controllers build must not throw
        $header = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $pdf->filename($plan), $pdf->asciiFilename($plan));
        self::assertStringStartsWith('inline; filename=', $header);
        self::assertStringNotContainsString('/', $pdf->asciiFilename($plan));
    }

    public function testEmptyTitle(): void
    {
        $pdf = static::getContainer()->get(MediaPlanPdf::class);

        self::assertSame('Медиаплан.pdf', $pdf->filename((new MediaPlan())->setTitle(' / ')));
    }
}
