<?php

declare(strict_types=1);
namespace App\Command;
use App\Entity\Package;
use App\Service\PackageResources;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand('app:resources:refresh', 'Refresh one GitHub repository Website field and show its discovered resource links')]
final readonly class PackageResourcesRefreshCommand
{
    public function __construct(private EntityManagerInterface $em, private HttpClientInterface $http, private PackageResources $resources,
        #[Autowire(env: 'default::GITHUB_TOKEN')] private ?string $githubToken = null) {}
    public function __invoke(#[Argument] string $name, SymfonyStyle $io): int
    {
        $package = $this->em->getRepository(Package::class)->findOneBy(['name'=>$name]);
        if (!$package) { $io->error('Unknown package: '.$name); return 1; }
        $url = $package->canonicalUrl ?? $package->sourceUrl;
        if (!preg_match('~^https://github\.com/([^/]+)/([^/]+?)(?:\.git)?/?$~i', $url ?? '', $match)) {
            $io->error('This command refreshes GitHub repository metadata only.'); return 1;
        }
        $options = ['headers'=>['Accept'=>'application/vnd.github+json'], 'timeout'=>10, 'max_duration'=>15, 'max_redirects'=>0];
        if ($this->githubToken) { $options['auth_bearer'] = $this->githubToken; }
        $data = $this->http->request('GET', 'https://api.github.com/repos/'.rawurlencode($match[1]).'/'.rawurlencode($match[2]), $options)->toArray();
        $probe = $package->canonicalProbe ?? [];
        $probe['homepageUrl'] = $data['homepage'] ?: null;
        $probe['description'] = $data['description'] ?: null;
        $probe['metadataCheckedAt'] = gmdate(DATE_ATOM);
        $package->canonicalProbe = $probe;
        $this->em->flush();
        $links = $this->resources->forPackage($package);
        $io->table(['Resource','URL','Source'], array_map(static fn (array $link): array => [$link['label'],$link['url'],$link['source']], $links));
        if (!$probe['homepageUrl']) { $io->note('GitHub has no Website field set for this repository.'); }
        return 0;
    }
}
