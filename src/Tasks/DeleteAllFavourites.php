<?php

namespace Sunnysideup\PageFavouritesBookmarker\Tasks;

use Symfony\Component\Console\Input\InputInterface;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use SilverStripe\Control\Director;
use SilverStripe\Dev\BuildTask;
use Sunnysideup\PageFavouritesBookmarker\Model\Bookmark;
use Sunnysideup\PageFavouritesBookmarker\Model\BookmarkList;
use Sunnysideup\PageFavouritesBookmarker\Model\BookmarkUrl;

class DeleteAllFavourites extends BuildTask
{
    protected string $title = 'Delete all favourites';

    protected static string $description = 'Deletes all favourites - use with caution! Shows what would be deleted unless --confirm=1 is added.';

    protected static string $commandName = 'deleteallfavourites';

    public function getOptions(): array
    {
        return [
            new InputOption('confirm', null, InputOption::VALUE_REQUIRED, 'Set to 1 to really delete (CLI only)', '0'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $confirmed = (bool) $input->getOption('confirm');
        if ($confirmed) {
            if (! Director::is_cli()) {
                $output->writeln('This task can only be run on the command line.');

                return Command::FAILURE;
            }
        } else {
            $output->writeln('DRY RUN: nothing is deleted. Add --confirm=1 to really delete all favourites.');
        }
        $classes = [
            Bookmark::class,
            BookmarkList::class,
            BookmarkUrl::class,
        ];
        foreach ($classes as $class) {
            $items = $class::get();
            $count = $items->count();
            if ($items && $count) {
                if ($confirmed) {
                    foreach ($items as $item) {
                        $item->delete();
                    }
                    echo 'Deleted ' . $count . ' items of class ' . $class . '<br />';
                } else {
                    echo 'Would delete ' . $count . ' items of class ' . $class . '<br />';
                }
            } else {
                echo 'No items of class ' . $class . '<br />';
            }
        }

        $output->writeln('done');
        return Command::SUCCESS;
    }
}
