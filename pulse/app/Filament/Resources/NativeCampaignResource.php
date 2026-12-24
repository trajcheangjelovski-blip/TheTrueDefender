<?php

namespace App\Filament\Resources;

use App\Filament\Resources\NativeCampaignResource\Pages;
use App\Models\NativeCampaign;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class NativeCampaignResource extends Resource
{
    protected static ?string $model = NativeCampaign::class;

    protected static ?string $navigationIcon = 'heroicon-o-megaphone';

    protected static ?string $navigationGroup = 'Ads';

    protected static ?string $navigationLabel = 'Ad Campaigns';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('manage_ads') ?? false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Campaign')->schema([
                Forms\Components\Toggle::make('is_enabled')
                    ->label('Campaign live')
                    ->helperText('Master switch — off hides every creative in this campaign everywhere.')
                    ->default(true),

                Forms\Components\Toggle::make('floating_enabled')
                    ->label('Show floating ad')
                    ->helperText('The bottom-right floating ad (appears after 20s or 40% scroll). Independent of the in-article ads.')
                    ->default(true),

                Forms\Components\TextInput::make('name')
                    ->required()
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn ($state, Forms\Set $set, ?NativeCampaign $record) =>
                        $record ? null : $set('slug', Str::slug((string) $state))),

                Forms\Components\TextInput::make('slug')
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->helperText('Used as the default utm_campaign value.'),

                Forms\Components\TextInput::make('destination_url')
                    ->label('Landing page URL')
                    ->url()
                    ->required()
                    ->helperText('Where clicks go. Individual creatives may override this.'),

                Forms\Components\TextInput::make('sponsor_label')
                    ->label('Sponsor label')
                    ->placeholder('Sponsored by TerraGuards')
                    ->helperText('Shown on every ad so it is clearly marked as advertising.'),
            ])->columns(1),

            Forms\Components\Section::make('UTM tagging')->schema([
                Forms\Components\TextInput::make('utm_source')->default('thetruedefender'),
                Forms\Components\TextInput::make('utm_medium')->default('native'),
                Forms\Components\TextInput::make('utm_campaign')
                    ->placeholder('(defaults to the slug)')
                    ->helperText('Leave blank to use the slug.'),
            ])->columns(3)->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->weight('bold')->searchable(),
                Tables\Columns\IconColumn::make('is_enabled')->boolean()->label('Live'),
                Tables\Columns\IconColumn::make('floating_enabled')->boolean()->label('Floating'),
                Tables\Columns\TextColumn::make('creatives_count')->counts('creatives')->label('Creatives'),
                Tables\Columns\TextColumn::make('impressions')->label('Impr.')->numeric(),
                Tables\Columns\TextColumn::make('clicks')->numeric(),
                Tables\Columns\TextColumn::make('ctr')->label('CTR')
                    ->state(fn (NativeCampaign $r) => $r->impressions > 0
                        ? round($r->clicks / $r->impressions * 100, 2) . '%'
                        : '—'),
            ])
            ->actions([
                Tables\Actions\Action::make('toggle')
                    ->label(fn (NativeCampaign $r) => $r->is_enabled ? 'Pause' : 'Go live')
                    ->icon(fn (NativeCampaign $r) => $r->is_enabled ? 'heroicon-m-pause' : 'heroicon-m-play')
                    ->color(fn (NativeCampaign $r) => $r->is_enabled ? 'warning' : 'success')
                    ->action(fn (NativeCampaign $r) => $r->update(['is_enabled' => ! $r->is_enabled])),
                Tables\Actions\Action::make('toggleFloating')
                    ->label(fn (NativeCampaign $r) => $r->floating_enabled ? 'Hide floating' : 'Show floating')
                    ->icon('heroicon-m-arrows-pointing-out')
                    ->color('gray')
                    ->action(fn (NativeCampaign $r) => $r->update(['floating_enabled' => ! $r->floating_enabled])),
                Tables\Actions\EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNativeCampaigns::route('/'),
            'create' => Pages\CreateNativeCampaign::route('/create'),
            'edit' => Pages\EditNativeCampaign::route('/{record}/edit'),
        ];
    }
}
