<?php

namespace App\Filament\Resources\Feedback\Pages;

use App\Filament\Resources\Feedback\FeedbackResource;
use App\Services\Feedback\ModelMistakes;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListFeedback extends ListRecords
{
    protected static string $resource = FeedbackResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label(__('admin.feedback.export'))
                ->icon(Heroicon::ArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => app(ModelMistakes::class)->all()['cases'] !== [])
                ->action(fn (): StreamedResponse => response()->streamDownload(function (): void {
                    echo json_encode(app(ModelMistakes::class)->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }, 'cases-from-feedback.json')),
        ];
    }
}
