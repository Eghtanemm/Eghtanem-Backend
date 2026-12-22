<?php

namespace App\Filament\Resources\PushNotificationCampaignResource\Pages;

use App\Filament\Resources\PushNotificationCampaignResource;
use App\Services\Notifications\PushCampaignService;
use Filament\Forms\Components\Wizard\Step;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class CreatePushNotificationCampaign extends CreateRecord
{
    use CreateRecord\Concerns\HasWizard;

    protected static string $resource = PushNotificationCampaignResource::class;

    protected static ?string $title = 'Send push notification';

    protected static bool $canCreateAnother = false;

    protected function getSteps(): array
    {
        return [
            Step::make('Target')
                ->icon('heroicon-o-user-group')
                ->schema(PushNotificationCampaignResource::targetSchema()),
            Step::make('Content')
                ->icon('heroicon-o-pencil-square')
                ->schema(PushNotificationCampaignResource::contentSchema()),
            Step::make('Review')
                ->icon('heroicon-o-eye')
                ->schema(PushNotificationCampaignResource::reviewSchema()),
        ];
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PushCampaignService::class)->createAndDispatch($data, auth()->user());
        } catch (InvalidArgumentException $e) {
            Notification::make()
                ->danger()
                ->title('Notification not sent')
                ->body($e->getMessage())
                ->send();

            $this->halt();
        }
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('Push notification queued')
            ->body('Sending happens in the background. Check the details page for results.');
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
