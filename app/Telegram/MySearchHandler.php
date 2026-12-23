<?php

namespace App\Telegram;

use App\Matching\SearchStatus;
use App\Models\Search;
use App\Models\User;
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
        $user = $this->person($bot);
        $search = $user->search;

        if ($search === null) {
            $bot->sendMessage(__('search.none'), reply_markup: Menu::keyboard($user));

            return;
        }

        $bot->sendMessage($this->summary->text($search), parse_mode: ParseMode::HTML, reply_markup: $this->buttons($search));
    }

    public function pause(Nutgram $bot, string $id): void
    {
        $this->switchTo(SearchStatus::Paused, $bot, $id);
    }

    public function resume(Nutgram $bot, string $id): void
    {
        $this->switchTo(SearchStatus::Active, $bot, $id);
    }

    public function askToDelete(Nutgram $bot, string $id): void
    {
        $search = $this->pressed($bot, $id);
        if ($search === null) {
            return;
        }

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
        if ($search === null) {
            return;
        }

        $search->delete();
        PressedMessage::edit($bot, __('search.deleted'));
        // An edited message cannot change the menu, and it still offers the deleted search
        $bot->sendMessage(__('search.none'), reply_markup: Menu::keyboard($this->person($bot)));
    }

    public function keep(Nutgram $bot, string $id): void
    {
        $search = $this->pressed($bot, $id);
        if ($search !== null) {
            $this->show($bot, $search);
        }
    }

    private function switchTo(SearchStatus $status, Nutgram $bot, string $id): void
    {
        $search = $this->pressed($bot, $id);
        if ($search === null) {
            return;
        }

        $search->update(['status' => $status]);
        $this->show($bot, $search);
    }

    /**
     * The search whose button was pressed. The id comes from Telegram and may be made
     * up, so it is looked for only among the searches of this person.
     */
    private function pressed(Nutgram $bot, string $id): ?Search
    {
        $search = $this->person($bot)->search()->find($id);

        // Until this the button shows that it is loading
        $search === null
            ? $bot->answerCallbackQuery(text: __('search.gone'))
            : $bot->answerCallbackQuery();

        return $search;
    }

    /** OnlyPeopleInside has already checked that they are here */
    private function person(Nutgram $bot): User
    {
        return User::where('telegram_id', $bot->userId())->firstOrFail();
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

        return (new InlineKeyboardMarkup)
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
