<?php

namespace App\Filament\Resources;

use App\Enums\PushCampaignStatus;
use App\Enums\PushTargetType;
use App\Filament\Resources\PushNotificationCampaignResource\Pages;
use App\Models\PushNotificationCampaign;
use App\Models\User;
use App\Services\Firebase\FcmNotificationService;
use App\Services\Firebase\PushMessage;
use Closure;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class PushNotificationCampaignResource extends Resource
{
    protected static ?string $model = PushNotificationCampaign::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    protected static ?string $navigationGroup = 'User Management';

    protected static ?string $navigationLabel = 'Push Notifications';

    protected static ?string $modelLabel = 'push notification';

    protected static ?string $pluralModelLabel = 'push notifications';

    /**
     * FCM rejects messages whose payload exceeds 4 KB.
     */
    private const MAX_DATA_BYTES = 3500;

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * @return array<Forms\Components\Component>
     */
    public static function targetSchema(): array
    {
        return [
            Forms\Components\Radio::make('target_type')
                ->label('Send to')
                ->options(PushTargetType::options())
                ->descriptions([
                    PushTargetType::ALL_USERS->value => 'Broadcast through the "'.self::allUsersTopic().'" topic every app installation subscribes to.',
                    PushTargetType::USERS->value => 'Send to the registered devices of the selected users.',
                    PushTargetType::TOPIC->value => 'Send to devices subscribed to a specific FCM topic.',
                ])
                ->default(PushTargetType::ALL_USERS->value)
                ->required()
                ->live(),

            Forms\Components\Select::make('target_user_ids')
                ->label('Users')
                ->multiple()
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => User::query()
                    ->where(fn ($query) => $query
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"))
                    ->withCount('fcmTokens')
                    ->orderBy('name')
                    ->limit(50)
                    ->get()
                    ->mapWithKeys(fn (User $user) => [$user->id => self::userOptionLabel($user)])
                    ->all())
                ->getOptionLabelsUsing(fn (array $values): array => User::query()
                    ->whereIn('id', $values)
                    ->withCount('fcmTokens')
                    ->get()
                    ->mapWithKeys(fn (User $user) => [$user->id => self::userOptionLabel($user)])
                    ->all())
                ->helperText('Users without a registered device will not receive anything.')
                ->visible(fn (Get $get) => $get('target_type') === PushTargetType::USERS->value)
                ->required(fn (Get $get) => $get('target_type') === PushTargetType::USERS->value),

            Forms\Components\TextInput::make('target_value')
                ->label('Topic')
                ->datalist(fn () => self::knownTopics())
                ->maxLength(255)
                ->regex(FcmNotificationService::TOPIC_PATTERN)
                ->validationMessages(['regex' => 'Topics may only contain letters, numbers and - _ . ~ %'])
                ->helperText('The mobile app must subscribe to this topic to receive the notification.')
                ->visible(fn (Get $get) => $get('target_type') === PushTargetType::TOPIC->value)
                ->required(fn (Get $get) => $get('target_type') === PushTargetType::TOPIC->value),
        ];
    }

    /**
     * @return array<Forms\Components\Component>
     */
    public static function contentSchema(): array
    {
        return [
            Forms\Components\TextInput::make('title')
                ->required()
                ->maxLength(150)
                ->live(onBlur: true),

            Forms\Components\Textarea::make('body')
                ->required()
                ->maxLength(1000)
                ->rows(4)
                ->live(onBlur: true),

            Forms\Components\Textarea::make('data')
                ->label('Custom data payload (JSON, optional)')
                ->placeholder('{"screen": "video", "video_id": 12}')
                ->helperText('A flat JSON object delivered to the app with the notification. Non-string values are sent as strings.')
                ->rows(4)
                ->rules([fn (): Closure => self::jsonDataRule()])
                ->live(onBlur: true)
                ->dehydrateStateUsing(fn (?string $state) => self::decodeData($state)),
        ];
    }

    /**
     * @return array<Forms\Components\Component>
     */
    public static function reviewSchema(): array
    {
        return [
            Forms\Components\Placeholder::make('review_target')
                ->label('Audience')
                ->content(fn (Get $get) => self::describeTarget(
                    $get('target_type'),
                    $get('target_value'),
                    (array) $get('target_user_ids'),
                )),
            Forms\Components\Placeholder::make('review_title')
                ->label('Title')
                ->content(fn (Get $get) => $get('title') ?: '-'),
            Forms\Components\Placeholder::make('review_body')
                ->label('Body')
                ->content(fn (Get $get) => $get('body') ?: '-'),
            Forms\Components\Placeholder::make('review_data')
                ->label('Data payload')
                ->content(function (Get $get) {
                    $data = self::decodeData($get('data'));

                    return $data
                        ? new HtmlString('<pre class="text-xs">'.e(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</pre>')
                        : 'None';
                }),
            Forms\Components\Placeholder::make('review_note')
                ->hiddenLabel()
                ->content('The notification is queued and sent in the background. Results appear in the notification history.'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->sortable(),
                Tables\Columns\TextColumn::make('title')
                    ->searchable()
                    ->limit(40),
                Tables\Columns\TextColumn::make('target_type')
                    ->label('Target')
                    ->badge()
                    ->formatStateUsing(fn (PushTargetType $state) => $state->label())
                    ->description(fn (PushNotificationCampaign $record) => self::shortTarget($record)),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (PushCampaignStatus $state) => $state->label())
                    ->color(fn (PushCampaignStatus $state) => $state->color()),
                Tables\Columns\TextColumn::make('total_recipients')
                    ->label('Devices')
                    ->placeholder('Topic'),
                Tables\Columns\TextColumn::make('successful_sends')
                    ->label('Accepted'),
                Tables\Columns\TextColumn::make('failed_sends')
                    ->label('Failed'),
                Tables\Columns\TextColumn::make('sender.name')
                    ->label('Sent by')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('sent_at')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('-'),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(PushCampaignStatus::options()),
                Tables\Filters\SelectFilter::make('target_type')
                    ->label('Target')
                    ->options(PushTargetType::options()),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->poll('15s')
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Content')
                    ->schema([
                        Infolists\Components\TextEntry::make('title'),
                        Infolists\Components\TextEntry::make('body')
                            ->columnSpanFull(),
                        Infolists\Components\KeyValueEntry::make('data')
                            ->label('Data payload')
                            ->columnSpanFull()
                            ->visible(fn (PushNotificationCampaign $record) => ! empty($record->data)),
                    ])
                    ->columns(2),

                Infolists\Components\Section::make('Target')
                    ->schema([
                        Infolists\Components\TextEntry::make('target_type')
                            ->label('Type')
                            ->badge()
                            ->formatStateUsing(fn (PushTargetType $state) => $state->label()),
                        Infolists\Components\TextEntry::make('target_value')
                            ->label('Topic')
                            ->visible(fn (PushNotificationCampaign $record) => $record->target_type !== PushTargetType::USERS),
                        Infolists\Components\TextEntry::make('target_users')
                            ->label('Users')
                            ->state(fn (PushNotificationCampaign $record) => self::targetUserNames($record))
                            ->visible(fn (PushNotificationCampaign $record) => $record->target_type === PushTargetType::USERS),
                    ])
                    ->columns(2),

                Infolists\Components\Section::make('Delivery')
                    ->schema([
                        Infolists\Components\TextEntry::make('status')
                            ->badge()
                            ->formatStateUsing(fn (PushCampaignStatus $state) => $state->label())
                            ->color(fn (PushCampaignStatus $state) => $state->color()),
                        Infolists\Components\TextEntry::make('total_recipients')
                            ->label('Targeted devices')
                            ->placeholder('Not reported for topics'),
                        Infolists\Components\TextEntry::make('successful_sends')
                            ->label('Accepted by Firebase'),
                        Infolists\Components\TextEntry::make('failed_sends')
                            ->label('Failed'),
                        Infolists\Components\TextEntry::make('invalid_tokens_removed')
                            ->label('Invalid tokens removed'),
                        Infolists\Components\TextEntry::make('firebase_message_id')
                            ->label('Firebase message ID')
                            ->placeholder('-')
                            ->copyable(),
                        Infolists\Components\TextEntry::make('delivery_note')
                            ->hiddenLabel()
                            ->columnSpanFull()
                            ->color('gray')
                            ->state(fn (PushNotificationCampaign $record) => $record->target_type === PushTargetType::USERS
                                ? '"Accepted" means Firebase accepted the message for the device; it does not confirm the user saw it.'
                                : 'Topic messages are accepted by Firebase once; FCM does not report per-device delivery for topics.'),
                        Infolists\Components\TextEntry::make('error_summary')
                            ->label('Errors')
                            ->placeholder('None')
                            ->columnSpanFull()
                            ->formatStateUsing(fn (?string $state) => $state ? new HtmlString(nl2br(e($state))) : null),
                    ])
                    ->columns(3),

                Infolists\Components\Section::make('History')
                    ->schema([
                        Infolists\Components\TextEntry::make('sender.name')
                            ->label('Sent by')
                            ->placeholder('-'),
                        Infolists\Components\TextEntry::make('created_at')
                            ->dateTime(),
                        Infolists\Components\TextEntry::make('started_at')
                            ->dateTime()
                            ->placeholder('-'),
                        Infolists\Components\TextEntry::make('sent_at')
                            ->dateTime()
                            ->placeholder('-'),
                    ])
                    ->columns(4),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPushNotificationCampaigns::route('/'),
            'create' => Pages\CreatePushNotificationCampaign::route('/create'),
            'view' => Pages\ViewPushNotificationCampaign::route('/{record}'),
        ];
    }

    public static function allUsersTopic(): string
    {
        return (string) config('services.fcm.all_users_topic', 'all_users');
    }

    /**
     * @return array<string>
     */
    public static function knownTopics(): array
    {
        return PushNotificationCampaign::query()
            ->whereNotNull('target_value')
            ->distinct()
            ->limit(50)
            ->pluck('target_value')
            ->push(self::allUsersTopic())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function decodeData(?string $state): ?array
    {
        if (blank($state)) {
            return null;
        }

        $decoded = json_decode($state, true);

        return is_array($decoded) && $decoded !== [] ? $decoded : null;
    }

    private static function jsonDataRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (blank($value)) {
                return;
            }

            $decoded = json_decode((string) $value, true);

            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
                $fail('The data payload must be a JSON object, e.g. {"screen": "home"}.');

                return;
            }

            foreach (array_keys($decoded) as $key) {
                if (PushMessage::isReservedDataKey((string) $key)) {
                    $fail("The data key \"{$key}\" is reserved by Firebase.");

                    return;
                }
            }

            if (strlen(json_encode(PushMessage::normalizeData($decoded))) > self::MAX_DATA_BYTES) {
                $fail('The data payload is too large for a push notification.');
            }
        };
    }

    private static function userOptionLabel(User $user): string
    {
        $devices = $user->fcm_tokens_count ?? 0;

        return trim($user->name.' ('.($user->email ?? 'no email').')').' · '.$devices.' '.str('device')->plural($devices);
    }

    /**
     * @param  array<int|string>  $userIds
     */
    private static function describeTarget(?string $targetType, ?string $topic, array $userIds): string
    {
        return match ($targetType) {
            PushTargetType::ALL_USERS->value => 'All users (topic "'.self::allUsersTopic().'")',
            PushTargetType::TOPIC->value => 'Topic "'.($topic ?: '-').'"',
            PushTargetType::USERS->value => count($userIds).' selected '.str('user')->plural(count($userIds))
                .' with '.\App\Models\UserFcmToken::query()->whereIn('user_id', $userIds)->count().' registered device(s)',
            default => '-',
        };
    }

    private static function shortTarget(PushNotificationCampaign $record): ?string
    {
        return match ($record->target_type) {
            PushTargetType::USERS => count($record->target_user_ids ?? []).' '.str('user')->plural(count($record->target_user_ids ?? [])),
            default => $record->target_value,
        };
    }

    private static function targetUserNames(PushNotificationCampaign $record): string
    {
        $ids = $record->target_user_ids ?? [];
        $limit = 50;

        $names = User::query()
            ->whereIn('id', array_slice($ids, 0, $limit))
            ->pluck('name')
            ->implode(', ');

        $more = count($ids) - $limit;

        return $more > 0 ? "{$names} and {$more} more" : ($names ?: '-');
    }
}
