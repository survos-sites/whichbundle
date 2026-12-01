<?php

declare(strict_types=1);
namespace App\Tests;
use App\Entity\Package;
use App\Service\PackageResources;
use PHPUnit\Framework\TestCase;

final class PackageResourcesTest extends TestCase
{
    public function testCombinesDeclaredWebsiteDocsAndReferenceDemoWithoutDuplicates(): void
    {
        $p = new Package('example/widgets');
        $p->canonicalProbe = ['homepageUrl'=>'https://widgets.example/'];
        $p->data = ['homepage'=>'https://widgets.example', 'support'=>['docs'=>'https://widgets.readthedocs.io/en/latest/']];
        $p->readme = "[Try it][demo]\n\n[demo]: https://demo.widgets.example/\n\n[Documentation](https://widgets.readthedocs.io/en/latest/)";
        $links = (new PackageResources())->forPackage($p);
        self::assertSame(['demo','docs','website'], array_column($links, 'kind'));
        self::assertSame('GitHub Website', $links[2]['source']);
    }
    public function testRejectsUnsafeLinksRepositoriesAndCodeExamples(): void
    {
        $p = new Package('example/widgets');
        $p->data = ['homepage'=>'javascript:alert(1)'];
        $p->readme = "[Demo](https://github.com/example/widgets)\n[Docs](data:text/html,bad)\n[Demo](https://user:pass@example.org)\n```md\n[Demo](https://fake.example)\nhttps://fake.readthedocs.io/\n```\n<a href=\"https://real.example\">Live preview</a>";
        $links = (new PackageResources())->forPackage($p);
        self::assertCount(1, $links);
        self::assertSame('https://real.example', $links[0]['url']);
    }
    public function testReadTheDocsHomepageIsClassifiedAsDocumentation(): void
    {
        $p = new Package('example/widgets');
        $p->canonicalProbe = ['homepageUrl'=>'https://widgets.readthedocs.org/en/stable/'];
        self::assertSame('docs', (new PackageResources())->forPackage($p)[0]['kind']);
    }
}
