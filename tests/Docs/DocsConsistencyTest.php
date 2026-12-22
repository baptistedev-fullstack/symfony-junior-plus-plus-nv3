<?php

namespace App\Tests\Docs;

use App\Ticket\TicketDesk;
use App\Ticket\TicketText;
use App\Ticket\TicketWorkflow;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * La documentation de formation reste fidèle au projet : fichiers présents, liens et ancres valides, versions,
 * routes, transitions, comptes de démonstration et réglages chiffrés identiques au code.
 * Seuls les tests des routes et des transitions démarrent l'application, pour lire le routeur et le workflow.
 */
final class DocsConsistencyTest extends KernelTestCase
{
    private const string ROOT = __DIR__.'/../..';

    private const array CONCEPT_FILES = [
        '01-machine-a-etats.md',
        '02-as-workflow-et-yaml.md',
        '03-gardes-et-voters.md',
        '04-evenements-et-ecouteurs.md',
        '05-transaction-et-verrou.md',
        '06-journal-d-audit.md',
        '07-notifications.md',
        '08-tester-un-processus.md',
    ];

    public function testRequiredDocsExist(): void
    {
        $files = ['README.md', 'docs/arborescence.md', 'docs/versions.md', 'docs/base-de-donnees.md', 'docs/docker.md', 'docs/ci-cd.md', 'docs/diagramme.md', 'docs/formations/index.md'];
        foreach (self::CONCEPT_FILES as $file) {
            $files[] = 'docs/formations/'.$file;
        }
        foreach ($files as $file) {
            self::assertFileExists(self::ROOT.'/'.$file);
        }
    }

    public function testRelativeLinksResolve(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file) as $link) {
                ++$checked;
                if (null === $this->resolve($file, $link)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucun lien relatif trouvé.');
        self::assertSame([], $broken, 'Liens relatifs cassés.');
    }

    public function testDocsHideLocalPathsAndRealAddresses(): void
    {
        $found = [];
        foreach ([...$this->markdownFiles(), self::ROOT.'/AGENTS.md'] as $file) {
            $content = (string) file_get_contents($file);
            if (str_contains($content, '/Users/')) {
                $found[] = $this->fromRoot($file).' : chemin /Users/';
            }
            // Le prénom de la personne qui a écrit le niveau n'a pas sa place dans la doc ; le nom du dépôt public, si.
            if (1 === preg_match('/bapti(?!stedev-)/i', $content)) {
                $found[] = $this->fromRoot($file).' : nom de la personne';
            }
            // Un domaine sans point, comme dans « when@test », n'est pas une adresse.
            preg_match_all('/[\w.%+-]+@([\w-]+(?:\.[\w-]+)+)/u', $content, $matches);
            foreach (array_unique($matches[1]) as $domain) {
                if (!\in_array(strtolower($domain), ['example.com', 'example.org'], true)) {
                    $found[] = $this->fromRoot($file).' : adresse en @'.$domain;
                }
            }
        }

        self::assertSame([], $found, 'Chemin local, nom ou adresse email réelle dans la doc.');
    }

    public function testAnchorsPointToAnExistingHeading(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file, withInternalAnchors: true) as $link) {
                [$path, $anchor] = explode('#', $link, 2) + [1 => ''];
                $target = '' === $path ? $file : \dirname($file).'/'.$path;
                if ('' === $anchor || !str_ends_with($target, '.md')) {
                    continue;
                }
                ++$checked;
                if (!\in_array($anchor, $this->anchors($target), true)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucune ancre trouvée.');
        self::assertSame([], $broken, 'Ancres sans titre correspondant.');
    }

    public function testEveryConceptFileLinksToProjectCode(): void
    {
        $files = glob(self::ROOT.'/docs/formations/0*.md') ?: [];
        self::assertCount(8, $files);

        foreach ($files as $file) {
            $targets = array_map(fn (string $link): ?string => $this->resolve($file, $link), $this->relativeLinks($file));
            $codeLinks = array_filter($targets, static fn (?string $target): bool => null !== $target
                && 'README.md' !== $target
                && !str_starts_with($target, 'docs/'));

            self::assertNotEmpty($codeLinks, $this->fromRoot($file).' ne renvoie vers aucun fichier du projet.');
        }
    }

    public function testVersionsMatchLockFile(): void
    {
        $versions = $this->read('docs/versions.md');
        $composer = json_decode($this->read('composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        $lock = json_decode($this->read('composer.lock'), true, flags: \JSON_THROW_ON_ERROR);

        $locked = array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
        $direct = array_keys([...$composer['require'], ...$composer['require-dev']]);
        $packages = array_filter($direct, static fn (string $name): bool => str_contains($name, '/'));
        self::assertNotEmpty($packages);

        foreach ($packages as $package) {
            self::assertArrayHasKey($package, $locked);
            self::assertVersionRow($package, $locked[$package], $versions);
        }

        // La base est épinglée par digest ; son étiquette, qui donne les versions, est écrite en commentaire au-dessus.
        $dockerfile = $this->read('Dockerfile');
        self::assertMatchesRegularExpression('/^FROM dunglas\/frankenphp@sha256:[0-9a-f]{64}$/m', $dockerfile);
        if (1 !== preg_match('/^# dunglas\/frankenphp:([\d.]+)-php([\d.]+)-/m', $dockerfile, $image)) {
            self::fail('Le Dockerfile doit écrire l\'étiquette de sa base en commentaire.');
        }
        self::assertVersionRow('FrankenPHP', $image[1], $versions);
        self::assertVersionRow('PHP', $image[2], $versions);
        self::assertVersionRow('Symfony', $composer['extra']['symfony']['require'], $versions);

        // PostgreSQL et Mailpit sont épinglés par digest : versions.md recopie le début de chacun.
        $compose = $this->read('compose.yaml');
        foreach (['postgres' => 'PostgreSQL', 'axllent\/mailpit' => 'Mailpit'] as $image => $name) {
            if (1 !== preg_match('/^\s*image:\s*'.$image.'@sha256:([0-9a-f]{64})$/m', $compose, $digest)) {
                self::fail(sprintf('compose.yaml doit épingler %s par digest.', $name));
            }
            self::assertStringContainsString(substr($digest[1], 0, 12), $versions, sprintf('versions.md doit citer le digest de %s.', $name));
        }
        if (1 !== preg_match('/^FROM dunglas\/frankenphp@sha256:([0-9a-f]{64})$/m', $dockerfile, $base)) {
            self::fail('Le Dockerfile doit épingler FrankenPHP par digest.');
        }
        self::assertStringContainsString(substr($base[1], 0, 12), $versions, 'versions.md doit citer le digest de FrankenPHP.');
        // Le service PostgreSQL de la CI est le même que celui de compose.yaml.
        if (1 !== preg_match('/^\s*image: postgres@sha256:([0-9a-f]{64})$/m', $this->read('.github/workflows/ci.yml'), $ciDigest)) {
            self::fail('La CI doit épingler PostgreSQL par digest.');
        }
        if (1 !== preg_match('/^\s*image:\s*postgres@sha256:([0-9a-f]{64})$/m', $compose, $composeDigest)) {
            self::fail('compose.yaml doit épingler PostgreSQL par digest.');
        }
        self::assertSame($composeDigest[1], $ciDigest[1], 'La CI et compose.yaml doivent épingler le même PostgreSQL.');

        // Les actions de la CI sont épinglées par SHA, avec leur version en commentaire : versions.md la répète.
        preg_match_all('/uses:\s*([\w.-]+\/[\w.-]+)@[0-9a-f]{40}\s*#\s*v?([\d.]+)/', $this->read('.github/workflows/ci.yml'), $actions, \PREG_SET_ORDER);
        self::assertNotEmpty($actions, 'La CI doit épingler ses actions par SHA.');
        foreach ($actions as [, $action, $version]) {
            self::assertMatchesRegularExpression(sprintf('/`?%s`? \(?v?%s/', preg_quote($action, '/'), preg_quote($version, '/')), $versions, sprintf('versions.md doit citer %s %s.', $action, $version));
        }
    }

    /**
     * Les routes de l'application et leurs méthodes : le tableau du README suit le routeur.
     */
    public function testRoutesTableMatchesTheRouter(): void
    {
        $readme = $this->read('README.md');
        self::bootKernel();
        $routes = self::getContainer()->get('router')->getRouteCollection();

        $checked = 0;
        foreach ($routes as $name => $route) {
            if (str_starts_with((string) $name, '_')) {
                continue;
            }
            ++$checked;
            $methods = implode(', ', array_map(static fn (string $m): string => '`'.$m.'`', $route->getMethods()));
            self::assertStringContainsString(
                sprintf('| `%s` | %s | `%s` |', $name, $methods, $route->getPath()),
                $readme,
                sprintf('Le tableau des routes du README doit contenir la route %s.', $name),
            );
        }
        self::assertGreaterThan(0, $checked);
        self::assertSame($checked, preg_match_all('/^\| `app_\w+` \|/m', $readme), 'Le README décrit une route qui n\'existe pas.');
    }

    /**
     * Le tableau de docs/diagramme.md : mêmes transitions, mêmes états de départ et d'arrivée que la définition,
     * et un commentaire obligatoire exactement là où TicketDesk l'exige.
     */
    public function testTransitionTableMatchesTheWorkflow(): void
    {
        self::bootKernel();
        $definition = self::getContainer()->get(TicketWorkflow::class)->getDefinition();

        $expected = [];
        foreach ($definition->getTransitions() as $transition) {
            self::assertCount(1, $transition->getFroms());
            self::assertCount(1, $transition->getTos());
            $expected[$transition->getName()] = [$transition->getFroms()[0], $transition->getTos()[0]];
        }

        $documented = [];
        $comments = [];
        preg_match_all('/^\| `(\w+)` \| `(\w+)` \| `(\w+)` \| (aucun|facultatif|obligatoire) \|$/m', $this->read('docs/diagramme.md'), $rows, \PREG_SET_ORDER);
        foreach ($rows as [, $name, $from, $to, $comment]) {
            $documented[$name] = [$from, $to];
            $comments[$name] = $comment;
        }

        self::assertSame($expected, $documented, 'Le tableau de docs/diagramme.md doit lister les transitions du workflow, dans l\'ordre, avec leurs états.');
        // « obligatoire » vient de TicketDesk::COMMENT_REQUIRED. « aucun » et « facultatif » n'ont pas de constante : TicketDesk
        // accepte un commentaire partout, et c'est TicketController::actions() qui n'affiche pas de zone pour « take ». Ces deux
        // colonnes sont donc comparées à une liste écrite ICI, dans le test.
        $noTextArea = [TicketWorkflow::TAKE];
        foreach ($comments as $name => $comment) {
            $expectedComment = match (true) {
                \in_array($name, TicketDesk::COMMENT_REQUIRED, true) => 'obligatoire',
                \in_array($name, $noTextArea, true) => 'aucun',
                default => 'facultatif',
            };
            self::assertSame($expectedComment, $comment, sprintf('Le commentaire de « %s » est « %s » dans la doc, attendu « %s ».', $name, $comment, $expectedComment));
        }

        $states = $definition->getPlaces();
        self::assertStringContainsString(sprintf('Il y a **%d états** et **%d transitions**.', \count($states), \count($expected)), $this->read('docs/diagramme.md'));
    }

    /**
     * Les 252 cas de la matrice (6 états x 7 transitions x 6 profils), dont 16 permis : la fiche 8 les cite.
     */
    public function testTheMatrixFiguresAreTheOnesOfTheTest(): void
    {
        $matrix = new \ReflectionClass(\App\Tests\Ticket\TransitionMatrixTest::class);
        $profiles = $matrix->getConstant('PROFILES');
        $allowed = $matrix->getConstant('ALLOWED');
        self::assertIsArray($profiles);
        self::assertIsArray($allowed);

        self::bootKernel();
        $definition = self::getContainer()->get(TicketWorkflow::class)->getDefinition();
        $cases = \count($definition->getPlaces()) * \count($definition->getTransitions()) * \count($profiles);
        self::assertSame(252, $cases);

        $fiche = $this->read('docs/formations/08-tester-un-processus.md');
        self::assertStringContainsString(sprintf('%d cas', $cases), $fiche);
        self::assertStringContainsString(sprintf('%d cas permis', \count($allowed)), $fiche);
        self::assertStringContainsString(sprintf('%d refusés', $cases - \count($allowed)), $fiche);
    }

    /**
     * Les comptes du README sont ceux des données de démonstration : même adresse, même nom, même rôle, même mot de passe.
     */
    public function testDemonstrationAccountsMatchTheFixtures(): void
    {
        $fixtures = $this->read('src/DataFixtures/AppFixtures.php');
        preg_match_all('/\$this->member\(\$manager, \'([^\']+)\', \'([^\']+)\'(?:, \[Member::(ROLE_\w+)\])?\)/', $fixtures, $accounts, \PREG_SET_ORDER);
        self::assertCount(5, $accounts);

        $roles = ['' => 'membre', 'ROLE_AGENT' => 'agent', 'ROLE_MANAGER' => 'responsable'];
        $readme = $this->read('README.md');
        foreach ($accounts as $account) {
            self::assertStringContainsString(
                sprintf('| `%s` | %s | %s |', $account[1], $account[2], $roles[$account[3] ?? '']),
                $readme,
                sprintf('Le tableau des comptes du README doit contenir %s.', $account[1]),
            );
        }
        self::assertStringContainsString('`'.\App\DataFixtures\AppFixtures::PASSWORD.'`', $readme);
        self::assertSame(5, preg_match_all('/^\| `\w+@example\.com` \|/m', $readme), 'Le README décrit un compte qui n\'existe pas.');

        // Le nombre de tickets et d'historiques de la fiche sur la base.
        $tickets = preg_match_all('/\$add\(\'/', $fixtures);
        $events = preg_match_all('/^\s+\[TicketWorkflow::\w+, \$\w+, /m', $fixtures);
        $base = $this->read('docs/base-de-donnees.md');
        self::assertStringContainsString(sprintf('%d tickets', $tickets), $base);
        self::assertStringContainsString(sprintf('%d lignes d\'historique', $events), $base);
    }

    /**
     * Le port, les noms de service et l'ordre des commandes du README sont ceux de compose.yaml.
     */
    public function testReadmeCommandsMatchCompose(): void
    {
        $compose = Yaml::parseFile(self::ROOT.'/compose.yaml');
        $services = array_keys($compose['services']);
        sort($services);
        self::assertSame(['app', 'database', 'mailer', 'worker'], $services);
        self::assertStringContainsString('${APP_PORT:-8080}', $compose['services']['app']['ports'][0]);

        $readme = $this->read('README.md');
        self::assertStringContainsString('http://127.0.0.1:8080', $readme);

        foreach ($this->markdownFiles() as $file) {
            preg_match_all('/docker compose (?:exec(?: -T)?|port|logs|stop|start|restart) ([a-z]+)/', $this->contents($file), $used);
            foreach ($used[1] as $service) {
                self::assertContains($service, $services, sprintf('%s cite le service « %s », absent de compose.yaml.', $this->fromRoot($file), $service));
            }
        }

        // Le worker s'arrête sans la table messenger_messages : la base, les migrations, puis le worker, dans CHAQUE section.
        $sections = [
            'Démarrage avec Docker' => ['docker compose up -d --build --wait database app mailer', 'doctrine:migrations:migrate --no-interaction', 'docker compose up -d --wait worker'],
            'Démarrage avec la Symfony CLI' => ['docker compose up -d --wait database mailer', 'doctrine:migrations:migrate --no-interaction', 'messenger:consume async'],
        ];
        foreach ($sections as $title => $commands) {
            $start = strpos($readme, "\n## ".$title);
            self::assertIsInt($start, sprintf('Le README doit avoir la section « %s ».', $title));
            $end = strpos($readme, "\n## ", $start + 1);
            $section = substr($readme, $start, false === $end ? null : $end - $start);
            $previous = -1;
            foreach ($commands as $command) {
                $position = strpos($section, $command);
                self::assertIsInt($position, sprintf('La section « %s » doit contenir « %s ».', $title, $command));
                self::assertGreaterThan($previous, $position, sprintf('Dans « %s », « %s » vient trop tôt.', $title, $command));
                $previous = $position;
            }
        }
    }

    /**
     * Les chiffres que les fiches répètent viennent de la configuration : une valeur changée sans la doc fait échouer.
     */
    public function testDocumentedFiguresMatchTheConfiguration(): void
    {
        $retry = Yaml::parseFile(self::ROOT.'/config/packages/messenger.yaml')['messenger']['transports']['async']['retry_strategy'];
        $notifications = $this->read('docs/formations/07-notifications.md');
        foreach (['max_retries: '.$retry['max_retries'], 'delay: '.$retry['delay'], 'multiplier: '.$retry['multiplier'], 'max_delay: '.$retry['max_delay']] as $text) {
            self::assertStringContainsString('`'.$text.'`', $notifications, sprintf('La fiche 7 doit citer `%s`.', $text));
        }

        $limiter = Yaml::parseFile(self::ROOT.'/config/packages/rate_limiter.yaml')['rate_limiter']['outgoing_email'];
        self::assertStringContainsString(sprintf('`limit: %d`', $limiter['limit']), $notifications);
        self::assertStringContainsString(sprintf('`amount: %d`', $limiter['rate']['amount']), $notifications);
        self::assertStringContainsString(sprintf("`interval: '%s'`", $limiter['rate']['interval']), $notifications);

        $security = Yaml::parseFile(self::ROOT.'/config/packages/security.yaml')['security']['firewalls']['main']['login_throttling'];
        self::assertStringContainsString(sprintf('`max_attempts: %d`', $security['max_attempts']), $this->read('docs/formations/03-gardes-et-voters.md'));

        // Les limites de texte, écrites avec l'espace des milliers de TicketText::limit().
        $locking = $this->read('docs/formations/05-transaction-et-verrou.md');
        self::assertStringContainsString(sprintf('`COMMENT_MAX_LENGTH` vaut %s', TicketText::limit(TicketDesk::COMMENT_MAX_LENGTH)), $locking);
        self::assertSame(2000, TicketDesk::COMMENT_MAX_LENGTH, 'La documentation dit 2 000 caractères.');
    }

    /**
     * Cherche une ligne de tableau : le nom et la version doivent être sur la même ligne.
     */
    private static function assertVersionRow(string $name, string $version, string $markdown): void
    {
        $row = sprintf('/^\|\s*`?%s`?\s*\|\s*`?%s`?\s*\|/m', preg_quote($name, '/'), preg_quote($version, '/'));

        self::assertMatchesRegularExpression($row, $markdown, sprintf('versions.md doit indiquer %s en version %s.', $name, $version));
    }

    /**
     * @return list<string>
     */
    private function markdownFiles(): array
    {
        $files = [self::ROOT.'/README.md'];
        if (!is_dir(self::ROOT.'/docs')) {
            return $files;
        }

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/docs', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ('md' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Renvoie les cibles des liens Markdown, sans les URL absolues. Les ancres de la page même (« #titre ») sont sur demande.
     *
     * @return list<string>
     */
    private function relativeLinks(string $file, bool $withInternalAnchors = false): array
    {
        // [^)\n \t] et non \s : après un setlocale() d'un autre test, \s reconnaît l'octet 0xA0, qui coupe un lien contenant « à ».
        preg_match_all('/\]\(([^)\n \t]*)[^)]*\)/', $this->withoutFences($file), $matches);

        $links = [];
        foreach ($matches[1] as $target) {
            if (!preg_match('#^https?://#', $target) && ($withInternalAnchors || !str_starts_with($target, '#'))) {
                $links[] = $target;
            }
        }

        return $links;
    }

    /**
     * Les ancres que GitHub donne aux titres : minuscules, accents gardés, ponctuation retirée, espaces en tirets.
     * Un titre répété reçoit « -1 », puis « -2 ».
     *
     * @return list<string>
     */
    private function anchors(string $file): array
    {
        preg_match_all('/^#{1,6} +(.+)$/m', $this->withoutFences($file), $matches);

        $anchors = [];
        $seen = [];
        foreach ($matches[1] as $heading) {
            $text = self::replace('/\[([^\]]*)\]\([^)]*\)/', '$1', trim($heading));
            $anchor = str_replace(' ', '-', self::replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower($text)));
            $count = $seen[$anchor] ?? 0;
            $seen[$anchor] = $count + 1;
            $anchors[] = 0 === $count ? $anchor : $anchor.'-'.$count;
        }

        return $anchors;
    }

    /**
     * preg_replace() rend null si l'expression échoue (UTF-8 invalide, par exemple) : le test doit alors échouer.
     */
    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, $subject);
        self::assertIsString($result, sprintf('Expression %s en échec sur « %s ».', $pattern, $subject));

        return $result;
    }

    /**
     * Le texte sans les blocs de code, y compris ceux d'une liste, qui sont en retrait.
     */
    private function withoutFences(string $file): string
    {
        return is_file($file) ? self::replace('/^ *```.*?^ *```/ms', '', self::contents($file)) : '';
    }

    /**
     * Renvoie le chemin de la cible depuis la racine, ou null si elle n'existe pas dans le projet.
     */
    private function resolve(string $file, string $link): ?string
    {
        $target = strtok($link, '#');
        $path = false === $target ? false : realpath(dirname($file).'/'.$target);
        if (false === $path) {
            return null;
        }

        $root = self::root();
        if ($path !== $root && !str_starts_with($path, $root.'/')) {
            return null;
        }

        return substr($path, strlen($root) + 1);
    }

    private function fromRoot(string $file): string
    {
        return substr(realpath($file) ?: $file, strlen(self::root()) + 1);
    }

    private function read(string $file): string
    {
        return file_exists(self::ROOT.'/'.$file) ? self::contents(self::ROOT.'/'.$file) : '';
    }

    private static function contents(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, sprintf('Lecture impossible : %s.', $path));

        return $contents;
    }

    private static function root(): string
    {
        $root = realpath(self::ROOT);
        self::assertIsString($root, 'La racine du projet est introuvable.');

        return $root;
    }
}
