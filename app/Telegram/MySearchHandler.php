<?php

namespace App\Telegram;

use App\Matching\SearchStatus;
use App\Models\Search;
use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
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
        $search = $this->person($bot)?->search;

        if ($search === null) {
            $bot->sendMessage(__('search.none'), reply_markup: Menu::keyboard());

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

    private function switchTo(SearchStatus $status, Nutgram $bot, string $id): void
    {
        $search = $this->pressed($bot, $id);
        if ($search === null) {
            return;
        }

        $search->update(['status' => $status]);
        $this->edit($bot, $this->summary->text($search), $this->buttons($search));
    }

    /**
     * The search whose button was pressed. The id comes from Telegram and may be made
     * up, so it is looked for only among the searches of this person.
     */
    private function pressed(Nutgram $bot, string $id): ?Search
    {
        $search = $this->person($bot)?->search()->find($id);

        // Until this the button shows that it is loading
        $search === null
            ? $bot->answerCallbackQuery(text: __('search.gone'))
            : $bot->answerCallbackQuery();

        return $search;
    }

    private function person(Nutgram $bot): ?User
    {
        return User::firstWhere('telegram_id', $bot->userId());
    }

    /**
     * Changes the message the pressed button is under.
     */
    private function edit(Nutgram $bot, string $text, ?InlineKeyboardMarkup $buttons = null): void
    {
        try {
            $bot->editMessageText($text, parse_mode: ParseMode::HTML, reply_markup: $buttons);
        } catch (TelegramException $e) {
            // A second quick press: the first one has already changed the message
            if (! str_contains($e->getMessage(), 'message is not modified')) {
                throw $e;
            }
        }
    }

    private function buttons(Search $search): InlineKeyboardMarkup
    {
        $switch = $search->isPaused() ? 'resume' : 'pause';

        return (new InlineKeyboardMarkup)->addRow($this->button($switch, $search));
    }

    /**
     * @param  string  $action  a key in lang/uk/search.php and a route in routes/telegram.php
     */
    private function button(string $action, Search $search): InlineKeyboardButton
    {
        return new InlineKeyboardButton(__("search.buttons.{$action}"), callback_data: "search:{$action}:{$search->id}");
    }
}
