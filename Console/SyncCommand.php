<?php
declare(strict_types=1);

namespace Conciar\Connect\Console;

use Conciar\Connect\Model\Sync;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Does at once what the cron job does bit by bit.
 */
class SyncCommand extends Command
{
    /**
     * @param Sync $sync
     * @param State $state
     */
    public function __construct(private readonly Sync $sync, private readonly State $state)
    {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure()
    {
        $this->setName('conciar:sync')
            ->setDescription('Sync with Conciar now: orders, stock, shipments and all products')
            ->addOption('website', 'w', InputOption::VALUE_REQUIRED, 'Only the website with this ID')
            ->addOption('no-products', null, InputOption::VALUE_NONE, 'Leave out the run through all products');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_CRONTAB);
        } catch (LocalizedException) {
            $output->writeln('', OutputInterface::VERBOSITY_DEBUG); // Another command set it already.
        }
        $website = $input->getOption('website') === null ? null : (int) $input->getOption('website');
        if (!$input->getOption('no-products')) {
            $this->sync->products(PHP_INT_MAX >> 1, $website, true, static function (int $id, int $count) use ($output) {
                $output->writeln("Website $id: $count products linked", OutputInterface::VERBOSITY_VERBOSE);
            });
        }
        $this->sync->exchange($website, true);
        $problems = $this->sync->problems($website);
        if (!$problems) {
            $output->writeln('<comment>No website is connected to Conciar. Connect one under Stores > Configuration > Conciar.</comment>');
        }
        foreach ($problems as $id => $messages) {
            $output->writeln($messages ? array_map(static fn ($m) => "<error>Website $id: $m</error>", $messages) : "<info>Website $id: done</info>");
        }

        return array_filter($problems) ? Command::FAILURE : Command::SUCCESS;
    }
}
