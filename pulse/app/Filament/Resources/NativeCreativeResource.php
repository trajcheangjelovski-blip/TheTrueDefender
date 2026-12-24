<?php

namespace App\Filament\Resources;

use App\Filament\Resources\NativeCreativeResource\Pages;
use App\Models\NativeCreative;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class NativeCreativeResource extends Resource
{
    protected static ?string $model = NativeCreative::class;

    protected static ?string $navigationIcon = 'heroicon-o-photo';

    protected static ?string $navigationGroup = 'Ads';

    protected static ?string $navigationLabel = 'Ad Creatives';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('manage_ads') ?? false;
    }

    public static function form(Form $form): Form
    {
        $ctas = ['Watch the Video', 'Discover More', 'Find Out More', 'See How It Works'];

        return $form->schema([
            Forms\Components\Section::make('Creative')->schema([
                Forms\Components\Select::make('campaign_id')
                    ->relationship('campaign', 'name')
                    ->required()
                    ->native(false),

                Forms\Components\Toggle::make('is_enabled')
                    ->label('Enabled')
                    ->helperText('Off = this creative is skipped in rotation.')
                    ->default(true),

                Forms\Components\TextInput::make('label')
                    ->required()
                    ->helperText('Internal name / A-B id (also the default utm_content).'),

                Forms\Components\TextInput::make('headline')
                    ->required()
                    ->maxLength(120),

                Forms\Components\Textarea::make('description')
                    ->rows(2)
                    ->maxLength(400)
                    ->helperText('Keep it factual — no medical claims, cures or guaranteed results.'),

                Forms\Components\Select::make('cta_label')
                    ->label('Button text')
                    ->options(array_combine($ctas, $ctas))
                    ->default('Find Out More')
                    ->required()
                    ->native(false),
            ])->columns(1),

            Forms\Components\Section::make('Image')->schema([
                Forms\Components\Select::make('image_path')
                    ->label('Product image')
                    ->options(NativeCreative::imageOptions())
                    ->required()
                    ->live()
                    ->native(false)
                    ->helperText('Authorized TerraGuards images in public/ads/terraguards/. Dimensions are set automatically.'),

                Forms\Components\Placeholder::make('preview')
                    ->label('Preview')
                    ->content(fn (Forms\Get $get) => ($p = $get('image_path'))
                        ? new HtmlString('<img src="' . asset($p) . '" alt="" style="max-width:260px;border-radius:12px;border:1px solid rgba(255,255,255,.1)">')
                        : '—'),
            ])->columns(1),

            Forms\Components\Section::make('Destination & rotation')->schema([
                Forms\Components\TextInput::make('destination_url')
                    ->label('Destination URL override')
                    ->url()
                    ->placeholder('(uses the campaign landing page)')
                    ->helperText('Leave blank to use the campaign URL. A #watch fragment is kept after the UTM query.'),

                Forms\Components\TextInput::make('utm_content')
                    ->placeholder('(defaults to a slug of the label)'),

                Forms\Components\TextInput::make('weight')
                    ->numeric()->default(1)->minValue(1)->maxValue(100)
                    ->helperText('Higher = shown more often (A/B weighting).'),

                Forms\Components\TextInput::make('sort')
                    ->numeric()->default(0)
                    ->helperText('Lower sorts first.'),
            ])->columns(2)->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                Tables\Columns\ImageColumn::make('image_path')
                    ->label('Image')
                    ->height(44)->width(70)
                    ->extraImgAttributes(['style' => 'object-fit:cover;border-radius:6px'])
                    ->getStateUsing(fn (NativeCreative $r) => $r->image_path ? asset($r->image_path) : null),
                Tables\Columns\TextColumn::make('headline')->wrap()->weight('bold')->searchable()
                    ->description(fn (NativeCreative $r) => $r->campaign?->name),
                Tables\Columns\IconColumn::make('is_enabled')->boolean()->label('On'),
                Tables\Columns\TextColumn::make('weight')->badge(),
                Tables\Columns\TextColumn::make('impressions')->label('Impr.')->numeric()->sortable(),
                Tables\Columns\TextColumn::make('clicks')->numeric()->sortable(),
                Tables\Columns\TextColumn::make('ctr')->label('CTR')
                    ->state(fn (NativeCreative $r) => $r->ctr() . '%'),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_enabled')->label('Enabled'),
                Tables\Filters\SelectFilter::make('campaign')->relationship('campaign', 'name'),
            ])
            ->actions([
                Tables\Actions\Action::make('toggle')
                    ->label(fn (NativeCreative $r) => $r->is_enabled ? 'Disable' : 'Enable')
                    ->icon(fn (NativeCreative $r) => $r->is_enabled ? 'heroicon-m-eye-slash' : 'heroicon-m-eye')
                    ->action(fn (NativeCreative $r) => $r->update(['is_enabled' => ! $r->is_enabled])),
                Tables\Actions\Action::make('stats')
                    ->label('Stats')
                    ->icon('heroicon-m-chart-bar')
                    ->modalHeading(fn (NativeCreative $r) => 'Per-placement CTR — ' . $r->headline)
                    ->modalContent(fn (NativeCreative $r) => view('filament.native-stats', ['creative' => $r->load('stats')]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Tables\Actions\EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNativeCreatives::route('/'),
            'create' => Pages\CreateNativeCreative::route('/create'),
            'edit' => Pages\EditNativeCreative::route('/{record}/edit'),
        ];
    }
}
