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

use Symfony\AI\Mate\Agent\AgentInstructionsMaterializer;
use Symfony\AI\Mate\Discovery\ComposerExtensionDiscovery;
use Symfony\AI\Mate\Service\ExtensionConfigSynchronizer;
use Symfony\AI\Mate\Skill\Model\SkillInstallResult;
use Symfony\AI\Mate\Skill\SkillDiscovery;
use Symfony\AI\Mate\Skill\SkillInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Discover Mate extensions installed via Composer.
 *
 * Scans for packages with extra.ai-mate configuration
 * and generates/updates mate/extensions.php with discovered extensions.
 * Also refreshes the managed Mate block in AGENTS.md and the CLAUDE.md import for coding agents.
 *
 * @phpstan-import-type ExtensionData from ComposerExtensionDiscovery
 *
 * @author Johannes Wachter <johannes@sulu.io>
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
#[AsCommand('discover', 'Discover Mate bridges installed via Composer')]
class DiscoverCommand extends Command
{
    public function __construct(
        private ComposerExtensionDiscovery $extensionDiscovery,
        private ExtensionConfigSynchronizer $extensionConfigSynchronizer,
        private AgentInstructionsMaterializer $instructionsMaterializer,
        private SkillDiscovery $skillDiscovery,
        private SkillInstaller $skillInstaller,
    ) {
        parent::__construct(self::getDefaultName());
    }

    public static function getDefaultName(): string
    {
        return 'discover';
    }

    public static function getDefaultDescription(): string
    {
        return 'Discover Mate bridges installed via Composer';
    }

    protected function configure(): void
    {
        $this->addOption('composer', null, InputOption::VALUE_NONE, 'Compact output for Composer scripts; a failure is reported as a warning and exits successfully');
        $this->addOption('ignore-missing-file', null, InputOption::VALUE_NONE, 'Exit successfully without doing any work when mate/extensions.php is missing (intended for Composer scripts wired by the Symfony Flex recipe)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $composerMode = $input->getOption('composer');

        if ($input->getOption('ignore-missing-file') && !$this->extensionConfigSynchronizer->extensionsFileExists()) {
            return Command::SUCCESS;
        }

        if (!$composerMode) {
            return $this->discover($io, false);
        }

        // A Composer script that calls discover must not abort composer install when discovery breaks.
        try {
            return $this->discover($io, true);
        } catch (\Throwable $e) {
            $io->getErrorStyle()->writeln('<comment>AI Mate:</comment> Extension discovery failed: '.$e->getMessage());

            return Command::SUCCESS;
        }
    }

    private function discover(SymfonyStyle $io, bool $composerMode): int
    {
        $extensions = $this->extensionDiscovery->discover();
        $rootProjectExtension = $this->extensionDiscovery->discoverRootProject();

        $combinedForSkills = $extensions;
        $combinedForSkills['_custom'] = $rootProjectExtension;
        $discoveredSkills = $this->skillDiscovery->discover($combinedForSkills);

        if (!$composerMode) {
            $io->title('Extension Discovery');
            $io->text('Scanning for packages with <info>extra.ai-mate</info> configuration...');
            $io->newLine();
        }

        $count = \count($extensions);
        if (0 === $count && [] === $discoveredSkills) {
            // Everything is gone, but skills installed by a previous run may still be on disk:
            // reconcile against an empty discovery so their folders and entries are removed.
            if ($this->extensionConfigSynchronizer->extensionsFileExists()) {
                $skillInstallResult = $this->skillInstaller->install([]);
            }

            $materializationResult = $this->instructionsMaterializer->materializeForExtensions([
                '_custom' => $rootProjectExtension,
            ]);

            if ($composerMode) {
                $io->write('<info>AI Mate:</info> No extensions found.');
                if (isset($skillInstallResult)) {
                    $this->displayComposerSkillSummary($io, $skillInstallResult);
                }
                $this->displayLegacyInstructionsNotes($io, $rootProjectExtension, true);
            } else {
                $io->warning([
                    'No Mate extensions found.',
                    'Packages must have "extra.ai-mate" configuration in their composer.json.',
                ]);
                $this->displayInstructionsStatus($io, $materializationResult);
                if (isset($skillInstallResult)) {
                    $this->displaySkillSummary($io, $skillInstallResult);
                }
                $this->displayLegacyInstructionsNotes($io, $rootProjectExtension);
                $io->note('Run "composer require vendor/package" to install Mate extensions.');
            }

            return Command::SUCCESS;
        }

        $synchronizationResult = $this->extensionConfigSynchronizer->synchronize($extensions, $discoveredSkills);
        $newPackages = $synchronizationResult['new_packages'];
        $removedPackages = $synchronizationResult['removed_packages'];

        $skillInstallResult = $this->skillInstaller->install($discoveredSkills);

        $enabledExtensionsForInstructions = [
            '_custom' => $rootProjectExtension,
        ];

        foreach ($synchronizationResult['extensions'] as $packageName => $config) {
            if (!$config['enabled']) {
                continue;
            }

            if (!isset($extensions[$packageName])) {
                continue;
            }

            $enabledExtensionsForInstructions[$packageName] = $extensions[$packageName];
        }

        $materializationResult = $this->instructionsMaterializer->materializeForExtensions($enabledExtensionsForInstructions);

        if ($composerMode) {
            $this->displayComposerSummary($io, $count, $newPackages, $removedPackages);
            $this->displayComposerSkillSummary($io, $skillInstallResult);
            $this->displayLegacyInstructionsNotes($io, $rootProjectExtension, true);

            return Command::SUCCESS;
        }

        $io->section(\sprintf('Discovered %d Extension%s', $count, 1 === $count ? '' : 's'));
        $rows = [];
        foreach ($extensions as $packageName => $data) {
            $isNew = \in_array($packageName, $newPackages, true);
            $status = $isNew ? '<fg=green>NEW</>' : '<fg=gray>existing</>';
            $dirCount = \count($data['dirs']);
            $rows[] = [
                $status,
                $packageName,
                \sprintf('%d director%s', $dirCount, 1 === $dirCount ? 'y' : 'ies'),
            ];
        }
        $io->table(['Status', 'Package', 'Scan Directories'], $rows);

        $io->success(\sprintf('Configuration written to: %s', $synchronizationResult['file']));

        if (\count($newPackages) > 0) {
            $io->note(\sprintf('Added %d new extension%s. All extensions are enabled by default.', \count($newPackages), 1 === \count($newPackages) ? '' : 's'));
        }

        if (\count($removedPackages) > 0) {
            $io->warning([
                \sprintf('Removed %d extension%s no longer found:', \count($removedPackages), 1 === \count($removedPackages) ? '' : 's'),
                ...array_map(static fn ($pkg) => '  • '.$pkg, $removedPackages),
            ]);
        }

        $this->displayInstructionsStatus($io, $materializationResult);

        $this->displaySkillSummary($io, $skillInstallResult);

        $this->displayLegacyInstructionsNotes($io, $rootProjectExtension);

        $io->comment([
            'Next steps:',
            '  • Edit mate/extensions.php to enable/disable specific extensions',
        ]);

        return Command::SUCCESS;
    }

    private function displaySkillSummary(SymfonyStyle $io, SkillInstallResult $result): void
    {
        if ([] === $result->active && [] === $result->installed && [] === $result->removed && [] === $result->skipped) {
            return;
        }

        $io->section('Skills');

        if ([] !== $result->installed) {
            $io->text(\sprintf('Installed %d new skill%s: <info>%s</info>', \count($result->installed), 1 === \count($result->installed) ? '' : 's', implode(', ', $result->installed)));
        }

        if ([] !== $result->removed) {
            $io->text(\sprintf('Removed %d skill%s: %s', \count($result->removed), 1 === \count($result->removed) ? '' : 's', implode(', ', $result->removed)));
        }

        foreach ($result->skipped as $name => $reason) {
            $io->warning(\sprintf('Skipped %s: %s', $name, $reason));
        }

        foreach ($result->notices as $notice) {
            $io->note($notice);
        }

        $io->text(\sprintf('Total: <info>%d</info> skill(s) installed.', \count($result->active)));
    }

    private function displayComposerSkillSummary(SymfonyStyle $io, SkillInstallResult $result): void
    {
        if ([] === $result->installed && [] === $result->removed) {
            return;
        }

        $io->write(\sprintf('<bg=green;fg=white> AI Mate </> %d skill%s installed.', \count($result->active), 1 === \count($result->active) ? '' : 's'));

        foreach ($result->installed as $skill) {
            $io->write(\sprintf('  <fg=green>+</> %s', $skill));
        }
        foreach ($result->removed as $skill) {
            $io->write(\sprintf('  <fg=red>-</> %s', $skill));
        }

        $io->write('');
    }

    /**
     * @param string[] $newPackages
     * @param string[] $removedPackages
     */
    private function displayComposerSummary(SymfonyStyle $io, int $count, array $newPackages, array $removedPackages): void
    {
        $summary = \sprintf('%d extension%s synchronized', $count, 1 === $count ? '' : 's');

        $details = [];
        if (\count($newPackages) > 0) {
            $details[] = \sprintf('%d new', \count($newPackages));
        }
        if (\count($removedPackages) > 0) {
            $details[] = \sprintf('%d removed', \count($removedPackages));
        }
        if ([] !== $details) {
            $summary .= ' ('.implode(', ', $details).')';
        }

        $io->write('');
        $io->write(\sprintf('<bg=green;fg=white> AI Mate </> %s.', $summary));

        foreach ($newPackages as $package) {
            $io->write(\sprintf('  <fg=green>+</> %s', $package));
        }
        foreach ($removedPackages as $package) {
            $io->write(\sprintf('  <fg=red>-</> %s', $package));
        }

        $io->write('');
    }

    /**
     * Points out what older versions left behind: nothing is deleted, the project owns these files.
     *
     * @param ExtensionData $rootProjectExtension
     */
    private function displayLegacyInstructionsNotes(SymfonyStyle $io, array $rootProjectExtension, bool $composerMode = false): void
    {
        // The compact Composer output is written without line breaks.
        if ($composerMode && ($this->instructionsMaterializer->hasLegacyInstructionsFile() || isset($rootProjectExtension['instructions']))) {
            $io->newLine();
        }

        if ($this->instructionsMaterializer->hasLegacyInstructionsFile()) {
            $io->writeln(\sprintf('<comment>Note:</comment> %s is no longer generated or read by Mate (the skills carry that guidance now). You can delete it.', AgentInstructionsMaterializer::LEGACY_INSTRUCTIONS_FILE));
        }

        if (isset($rootProjectExtension['instructions'])) {
            $io->writeln(\sprintf('<comment>Note:</comment> "extra.ai-mate.instructions" in composer.json is deprecated and ignored. Move the content of %s into a skill.', $rootProjectExtension['instructions']));
        }
    }

    /**
     * @param array{agents_file_updated: bool, claude_file_updated: bool|null} $materializationResult
     */
    private function displayInstructionsStatus(SymfonyStyle $io, array $materializationResult): void
    {
        if ($materializationResult['agents_file_updated']) {
            $io->text('Updated <info>AGENTS.md</info> managed instructions block.');
        } else {
            $io->warning('Failed to update AGENTS.md managed instructions block.');
        }

        if (true === $materializationResult['claude_file_updated']) {
            $io->text('Updated <info>CLAUDE.md</info> to import AGENTS.md.');
        } elseif (false === $materializationResult['claude_file_updated']) {
            $io->warning('Failed to update CLAUDE.md to import AGENTS.md.');
        }
    }
}
