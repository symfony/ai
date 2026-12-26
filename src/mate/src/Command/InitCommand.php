<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Command;

use HelgeSverre\Toon\Toon;
use Symfony\AI\Mate\Agent\AgentInstructionsMaterializer;
use Symfony\AI\Mate\Exception\FileWriteException;
use Symfony\AI\Mate\Exception\InvalidArgumentException;
use Symfony\AI\Mate\Runtime\InvocationPhpVersionProbe;
use Symfony\AI\Mate\Service\FilePermissions;
use Symfony\AI\Mate\Skill\SkillTargets;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Add some config in the project root and scaffold integration helpers.
 * Basically do every thing you need to set things up.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
#[AsCommand('init', 'Initialize Mate configuration and directory structure')]
class InitCommand extends Command
{
    /**
     * Scaffolded files that may contain secrets or local configuration and must not be
     * world-readable.
     *
     * @var list<string>
     */
    private const SENSITIVE_FILES = [
        'mate/.env',
        'mate/config.php',
    ];

    private const BINARY = 'vendor/bin/mate';

    private string $invocation;

    /**
     * Null means no version is pinned, which is a project's choice and not a missing value: the
     * generated instructions promise the interpreter check only where it is actually on.
     */
    private ?string $phpVersion;

    /**
     * @var list<string>
     */
    private array $agents;

    /**
     * @param list<string> $agents
     */
    public function __construct(
        private string $rootDir,
        private AgentInstructionsMaterializer $instructionsMaterializer,
        private InvocationPhpVersionProbe $phpVersionProbe,
        string $invocation = self::BINARY,
        ?string $pinnedPhpVersion = null,
        array $agents = SkillTargets::DEFAULT_AGENTS,
    ) {
        // Seeded from the project's own parameters, so a run that keeps mate/config.php writes the
        // command and version that file configures rather than the template defaults.
        $this->invocation = $invocation;
        $this->phpVersion = $pinnedPhpVersion;
        $this->agents = SkillTargets::fromAgents($agents)->names();

        parent::__construct(self::getDefaultName());
    }

    public static function getDefaultName(): string
    {
        return 'init';
    }

    public static function getDefaultDescription(): string
    {
        return 'Initialize Mate configuration and directory structure';
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $io->title('AI Mate Initialization');
        $io->text('Setting up AI Mate configuration and directory structure...');
        $io->newLine();

        $actions = [];

        // Asked here for a fresh project, and again below if an existing mate/config.php is about
        // to be replaced. A run that keeps the file must not ask: the answer would be discarded
        // with the file, leaving AGENTS.md promising a command the project does not configure.
        if (!file_exists($this->rootDir.'/mate/config.php')) {
            $this->determineInvocation($io);
            $this->determineAgents($io);
        }

        $mateDir = $this->rootDir.'/mate';
        if (!is_dir($mateDir)) {
            mkdir($mateDir, FilePermissions::DIRECTORY, true);
            $actions[] = ['✓', 'Created', 'mate/ directory'];
        }

        $files = [
            'mate/extensions.php',
            'mate/config.php',
            'mate/.env',
            'mate/.gitignore',
            'mate/AGENT_INSTRUCTIONS.md',
        ];
        foreach ($files as $file) {
            $fullPath = $this->rootDir.'/'.$file;
            if (!file_exists($fullPath)) {
                $this->copyTemplate($file, $fullPath);
                $this->postCopyTemplateAction($file, $fullPath);
                $actions[] = ['✓', 'Created', $file];
            } elseif ($io->confirm(\sprintf('<question>%s already exists. Replace it with the template, discarding its current content?</question>', $fullPath), false)) {
                if ('mate/config.php' === $file) {
                    $this->determineInvocation($io);
                    $this->determineAgents($io);
                }

                unlink($fullPath);
                $this->copyTemplate($file, $fullPath);
                $this->postCopyTemplateAction($file, $fullPath);
                $actions[] = ['✓', 'Updated', $file];
            } else {
                $actions[] = ['○', 'Skipped', $file.' (already exists)'];
            }
        }

        $mateSrcDir = $this->rootDir.'/mate/src';
        if (!is_dir($mateSrcDir)) {
            mkdir($mateSrcDir, FilePermissions::DIRECTORY, true);
            file_put_contents($mateSrcDir.'/.gitignore', '');
            $actions[] = ['✓', 'Created', 'mate/src/ directory (for custom tools)'];
        } else {
            $actions[] = ['○', 'Exists', 'mate/src/ directory'];
        }

        $composerActions = $this->updateComposerJson();
        $actions = array_merge($actions, $composerActions);

        // The container was built before mate/config.php existed, so hand the values in directly.
        $materializationResult = $this->instructionsMaterializer
            ->withInvocation($this->invocation, $this->phpVersion)
            ->synchronizeFromCurrentInstructionsFile();
        if ($materializationResult['agents_file_updated']) {
            $actions[] = ['✓', 'Updated', 'AGENTS.md (AI Mate managed instructions block)'];
        } else {
            $actions[] = ['⚠', 'Warning', 'Could not update AGENTS.md managed instructions block'];
        }

        if (true === $materializationResult['claude_file_updated']) {
            $actions[] = ['✓', 'Updated', 'CLAUDE.md (imports AGENTS.md for Claude Code)'];
        } elseif (false === $materializationResult['claude_file_updated']) {
            $actions[] = ['⚠', 'Warning', 'Could not update CLAUDE.md to import AGENTS.md'];
        }

        $io->section('Summary');
        $io->table(['', 'Action', 'Item'], $actions);

        $io->success('AI Mate initialization complete!');

        $io->comment([
            'Next steps:',
            '  1. Run "composer dump-autoload" to register the Mate\\ autoloader',
            '  2. Add custom tools to mate/src/ (public methods with the #[MateTool] attribute)',
            '  3. Point your coding agent at the CLI; it reads mate/AGENT_INSTRUCTIONS.md and runs',
            \sprintf('     "%s tools:list", "tools:inspect <tool>" and "tools:call <tool> --<param>=<value>"', $this->invocation),
        ]);

        if (!class_exists(Toon::class)) {
            $io->note('Tip: install "helgesverre/toon" (composer require helgesverre/toon) to reduce tokens in tool responses.');
        }

        return Command::SUCCESS;
    }

    private function copyTemplate(string $template, string $destination): void
    {
        $directory = \dirname($destination);
        if (!is_dir($directory)) {
            mkdir($directory, FilePermissions::DIRECTORY, true);
        }

        copy(__DIR__.'/../../resources/'.$template, $destination);
    }

    private function postCopyTemplateAction(string $template, string $destination): void
    {
        // Both templates name the command the agent has to type, and AGENTS.md is about to
        // promise that same command. A stale `vendor/bin/mate` here would contradict it.
        if (\in_array($template, ['mate/config.php', 'mate/AGENT_INSTRUCTIONS.md'], true)) {
            $this->fillPlaceholders($destination);
        }

        // Restrict files that may contain secrets or local configuration so they are not
        // readable by other users on shared hosts.
        if (\in_array($template, self::SENSITIVE_FILES, true)) {
            @chmod($destination, FilePermissions::FILE);
        }
    }

    /**
     * Asks for the invocation and pins the PHP version behind it. Called only where the answer
     * reaches mate/config.php, so that the prompt, the probe and the generated instructions never
     * describe a command the project does not configure.
     */
    private function determineInvocation(SymfonyStyle $io): void
    {
        $this->invocation = $this->askInvocation($io);
        $this->phpVersion = \PHP_MAJOR_VERSION.'.'.\PHP_MINOR_VERSION;

        if (!$this->phpVersionProbe->isWrapped($this->invocation)) {
            return;
        }

        $io->text(\sprintf('Asking "%s" which PHP it runs...', $this->invocation));

        $detectedVersion = $this->phpVersionProbe->detect($this->invocation);

        if (null !== $detectedVersion) {
            $this->phpVersion = $detectedVersion;

            return;
        }

        $failure = $this->phpVersionProbe->lastFailure();

        $io->warning(\sprintf(
            'Could not determine which PHP version "%s" actually runs%s. Pinned "mate.php_version" to the current process\'s PHP "%s" instead; if that is not what "%s" runs, edit "mate.php_version" in mate/config.php by hand.',
            $this->invocation,
            null === $failure || '' === $failure ? '' : ' ('.$failure.')',
            $this->phpVersion,
            $this->invocation,
        ));
    }

    private function determineAgents(SymfonyStyle $io): void
    {
        $prompt = 'Which coding agents should Mate set up? Comma-separated: "claude" for Claude Code (.claude/skills/), "agents" for Codex, OpenCode and GitHub Copilot (.agents/skills/)';
        $answer = $io->ask($prompt, implode(', ', SkillTargets::DEFAULT_AGENTS));

        while (true) {
            $agents = \is_string($answer) ? array_map('trim', explode(',', $answer)) : SkillTargets::DEFAULT_AGENTS;

            try {
                $this->agents = SkillTargets::fromAgents($agents)->names();

                return;
            } catch (InvalidArgumentException $exception) {
                $io->warning($exception->getMessage());
            }

            // A closed input stream after an invalid answer must not accept the default.
            $answer = $io->ask($prompt.'. Leave blank to select both');
        }
    }

    /**
     * Asks how the coding agent should invoke Mate, defaulting to a container prefix when the
     * project looks containerized. Running Mate on the host of a containerized application
     * reports on the wrong runtime, and extensions may then behave differently too.
     */
    private function askInvocation(SymfonyStyle $io): string
    {
        $default = is_dir($this->rootDir.'/.ddev') ? 'ddev exec '.self::BINARY : self::BINARY;

        $answer = $io->ask(\sprintf('Which command should your coding agent use to run Mate? A wrapper alone ("symfony php", "ddev exec") is enough, "%s" is appended', self::BINARY), $default);

        if (!\is_string($answer) || '' === trim($answer)) {
            return $default;
        }

        return $this->completeInvocation(trim($answer));
    }

    /**
     * Accepts a full command as well as a bare wrapper, so that "symfony php" is not materialized
     * as "symfony php tools:list", which names no binary at all.
     */
    private function completeInvocation(string $answer): string
    {
        $tokens = preg_split('/\s+/', $answer);
        if (false === $tokens || [] === $tokens) {
            return self::BINARY;
        }

        $last = (string) end($tokens);
        if (str_contains(basename($last), 'mate')) {
            return $answer;
        }

        return $answer.' '.self::BINARY;
    }

    private function fillPlaceholders(string $destination): void
    {
        $contents = @file_get_contents($destination);
        if (false === $contents) {
            return;
        }

        // The template comments say null turns the check off, so an unknown version has to render
        // as that rather than as an empty string no guard could ever match.
        $version = null === $this->phpVersion ? 'null' : "'".$this->phpVersion."'";

        $contents = str_replace(
            ['##MATE_INVOCATION##', "'##MATE_PHP_VERSION##'", "'##MATE_AGENTS##'"],
            [$this->invocation, $version, $this->exportAgents()],
            $contents,
        );

        if (false === @file_put_contents($destination, $contents)) {
            throw new FileWriteException(\sprintf('Failed to write "%s".', $destination));
        }
    }

    private function exportAgents(): string
    {
        $agents = array_map(static fn (string $agent): string => var_export($agent, true), $this->agents);

        return '['.implode(', ', $agents).']';
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function updateComposerJson(): array
    {
        $composerJsonPath = $this->rootDir.'/composer.json';
        $actions = [];

        if (!file_exists($composerJsonPath)) {
            $actions[] = ['⚠', 'Warning', 'composer.json not found in project root'];

            return $actions;
        }

        $composerContent = file_get_contents($composerJsonPath);
        if (false === $composerContent) {
            $actions[] = ['✗', 'Error', 'Failed to read composer.json'];

            return $actions;
        }

        $composerJson = json_decode($composerContent, true);

        if (\JSON_ERROR_NONE !== json_last_error() || !\is_array($composerJson)) {
            $actions[] = ['✗', 'Error', 'Failed to parse composer.json: '.json_last_error_msg()];

            return $actions;
        }

        $modified = false;

        $composerJson['extra'] = \is_array($composerJson['extra'] ?? null) ? $composerJson['extra'] : [];
        $composerJson['autoload-dev'] = \is_array($composerJson['autoload-dev'] ?? null) ? $composerJson['autoload-dev'] : [];
        $composerJson['autoload-dev']['psr-4'] = \is_array($composerJson['autoload-dev']['psr-4'] ?? null) ? $composerJson['autoload-dev']['psr-4'] : [];

        if (!isset($composerJson['extra']['ai-mate'])) {
            $composerJson['extra']['ai-mate'] = [
                'extension' => false,
                'scan-dirs' => ['mate/src'],
                'includes' => ['mate/config.php'],
            ];
            $modified = true;
            $actions[] = ['✓', 'Added', 'extra.ai-mate configuration'];
        } else {
            $actions[] = ['○', 'Exists', 'extra.ai-mate configuration'];
        }

        if (!isset($composerJson['autoload-dev']['psr-4']['Mate\\'])) {
            $composerJson['autoload-dev']['psr-4']['Mate\\'] = 'mate/src/';
            $modified = true;
            $actions[] = ['✓', 'Added', 'Mate\\ autoloader'];
        } else {
            $actions[] = ['○', 'Exists', 'Mate\\ autoloader'];
        }

        if ($modified) {
            file_put_contents(
                $composerJsonPath,
                json_encode($composerJson, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n"
            );
            $actions[] = ['✓', 'Updated', 'composer.json'];
        }

        return $actions;
    }
}
