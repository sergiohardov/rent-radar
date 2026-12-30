<?php

namespace App\Telegram\Handlers;

use App\Enums\SearchStatus;
use App\Exceptions\OutdatedButton;
use App\Jobs\ShowResults;
use App\Models\City;
use App\Models\Search;
use App\Telegram\CurrentUser;
use App\Telegram\Menu;
use App\Telegram\PressedMessage;
use App\Telegram\SearchSummary;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The button "my search" of the menu shows what the bot is looking for. The buttons
 * under that message change the search, and the message changes with it.
 */
class MySearchHandler
{
    public function __construct(
        private readonly SearchSummary $summary,
    ) {}

    public function __invoke(Nutgram $bot): void
    {
        $user = CurrentUser::of($bot);
        $search = $user->search;

        if ($search === null) {
            $bot->sendMessage(__('search.none'), reply_markup: Menu::keyboard($user));

            return;
        }

        $bot->sendMessage($this->summary->text($search), parse_mode: ParseMode::HTML, reply_markup: $this->buttons($search));
    }

    public function more(Nutgram $bot, string $id): void
    {
        $search = $this->pressed($bot, $id);
        if (! $search->isPaused()) {
            Search::whereKey($search->id)->where('remaining', 0)->update(['remaining' => ShowResults::PAGE]);
            $bot->sendMessage($this->whatIsNext($search->city, 'search.wait'));
        }
    }

    public function pause(Nutgram $bot, string $id): void
    {
        $this->switchTo(SearchStatus::Paused, $bot, $id);
    }

    public function resume(Nutgram $bot, string $id): void
    {
        $search = $this->switchTo(SearchStatus::Active, $bot, $id);
        $bot->sendMessage($this->whatIsNext($search->city));
    }

    /**
     * When the person asks for flats: how soon they will come.
     *
     * @param  string  $whenRead  what to say when all the listings of the city are read
     */
    public function whatIsNext(City $city, string $whenRead = 'search.checking'): string
    {
        if (! $city->isCollecting()) {
            return __($whenRead);
        }

        $minutes = $city->minutesToCollect();

        return __('search.collecting', ['time' => __('search.collecting_time.'.match (true) {
            $minutes === null || $minutes > 60 => 'hours',
            $minutes > 10 => 'hour',
            default => 'minutes',
        })]);
    }

    public function askToDelete(Nutgram $bot, string $id): void
    {
        $search = $this->pressed($bot, $id);

        PressedMessage::edit($bot, __('search.delete'), (new InlineKeyboardMarkup)->addRow(
            $this->button('delete-yes', $search),
            $this->button('delete-no', $search),
        ));
    }

    /**
     * The database deletes the wishes and the decisions of the search with it.
     */
    public function delete(Nutgram $bot, string $id): void
    {
        $search = $this->pressed($bot, $id);

        $search->delete();
        PressedMessage::edit($bot, __('search.deleted'));
        // An edited message cannot change the menu, and it still offers the deleted search
        $bot->sendMessage(__('search.none'), reply_markup: Menu::keyboard(CurrentUser::of($bot)));
    }

    public function keep(Nutgram $bot, string $id): void
    {
        $this->show($bot, $this->pressed($bot, $id));
    }

    private function switchTo(SearchStatus $status, Nutgram $bot, string $id): Search
    {
        $search = $this->pressed($bot, $id);

        if ($search->status !== $status) {
            DB::transaction(function () use ($search, $status) {
                $search->update($status === SearchStatus::Active
                    ? ['status' => $status, 'started_at' => now(), 'remaining' => ShowResults::PAGE]
                    : ['status' => $status, 'remaining' => 0]);
                $search->clearUnsentCatalogDecisions();
            });
        }
        $this->show($bot, $search);

        return $search;
    }

    /**
     * The search whose button was pressed. The id comes from Telegram and may be made
     * up, so it is looked for only among the searches of this person.
     *
     * @throws OutdatedButton
     */
    public function pressed(Nutgram $bot, string $id): Search
    {
        $search = CurrentUser::of($bot)->search()->find($id) ?? throw new OutdatedButton(__('search.gone'));

        // Until this the button shows that it is loading
        $bot->answerCallbackQuery();

        return $search;
    }

    /**
     * In place of the message whose button was pressed.
     */
    public function show(Nutgram $bot, Search $search): void
    {
        PressedMessage::edit($bot, $this->summary->text($search), $this->buttons($search));
    }

    private function buttons(Search $search): InlineKeyboardMarkup
    {
        $switch = $search->isPaused() ? 'resume' : 'pause';

        $buttons = new InlineKeyboardMarkup;
        if (! $search->isPaused() && $search->started_at) {
            $buttons->addRow($this->button('more', $search));
        }

        return $buttons
            ->addRow($this->button('change', $search), $this->button($switch, $search))
            ->addRow($this->button('delete', $search));
    }

    /**
     * @param  string  $action  a key in lang/uk/search.php and a route in routes/telegram.php
     */
    private function button(string $action, Search $search): InlineKeyboardButton
    {
        return new InlineKeyboardButton(__("search.buttons.{$action}"), callback_data: "search:{$action}:{$search->id}");
    }
}
