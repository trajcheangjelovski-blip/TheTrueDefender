<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EditorReviewResource\Pages;
use App\Models\EditorReview;
use App\Services\OpenAiEditor;
use App\Support\TextDiff;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * Admin → Settings → OpenAI Editorial Monitor: every article the OpenAI editor reviewed or skipped, with the
 * local draft, the corrected text, the differences, reasons, evidence, searches, tokens, cost and timing.
 * Internal only (manage_settings); nothing here is ever shown on the public site.
 */
class EditorReviewResource extends Resource
{
    protected static ?string $model = EditorReview::class;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'OpenAI Editorial Monitor';

    protected static ?string $modelLabel = 'editor review';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('manage_settings') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function outcomeColor(?string $o): string
    {
        return match ($o) {
            'approved' => 'success', 'corrected' => 'info', 'held' => 'danger', 'sent_back' => 'warning', default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Reviewed')->since()->sortable()
                    ->tooltip(fn (EditorReview $r) => $r->created_at?->setTimezone('America/New_York')->format('M j, Y g:i A T')),
                Tables\Columns\TextColumn::make('post.title')->label('Article')->limit(60)->searchable()
                    ->url(fn (EditorReview $r) => $r->post_id ? PostResource::getUrl('edit', ['record' => $r->post_id]) : null),
                Tables\Columns\TextColumn::make('outcome')->badge()->color(fn (?string $state) => self::outcomeColor($state))
                    ->formatStateUsing(fn (?string $state) => str_replace('_', ' ', (string) $state)),
                Tables\Columns\TextColumn::make('reason_code')->label('Reason')
                    ->formatStateUsing(fn (?string $state) => OpenAiEditor::REASONS[$state] ?? $state)->wrap(),
                Tables\Columns\TextColumn::make('model')->toggleable(),
                Tables\Columns\IconColumn::make('second_opinion')->label('2nd opinion')
                    ->state(fn (EditorReview $r) => filled($r->second_opinion))->boolean()
                    ->tooltip(fn (EditorReview $r) => $r->second_opinion),
                Tables\Columns\TextColumn::make('calls')->numeric(),
                Tables\Columns\TextColumn::make('searches')->numeric(),
                Tables\Columns\TextColumn::make('usd')->label('Cost')->formatStateUsing(fn ($state) => '$' . number_format((float) $state, 4))->sortable(),
                Tables\Columns\TextColumn::make('duration_ms')->label('Time')->formatStateUsing(fn ($state) => number_format($state / 1000, 1) . ' s'),
                Tables\Columns\IconColumn::make('priority')->boolean(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('outcome')->options([
                    'approved' => 'Approved', 'corrected' => 'Corrected', 'sent_back' => 'Sent back to Ollama', 'held' => 'Held', 'skipped' => 'Skipped',
                ]),
                Tables\Filters\SelectFilter::make('reason_code')->label('Reason')->options(OpenAiEditor::REASONS),
            ])
            ->actions([Tables\Actions\ViewAction::make()]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $list = fn (?array $rows, callable $line) => new HtmlString($rows ? '<ul style="list-style:disc;padding-left:1.2rem">' . implode('', array_map(fn ($r) => '<li style="margin-bottom:.4rem">' . $line($r) . '</li>', $rows)) . '</ul>' : '—');

        return $infolist->schema([
            Infolists\Components\Section::make('Decision')->columns(4)->schema([
                Infolists\Components\TextEntry::make('outcome')->badge()->color(fn (?string $state) => self::outcomeColor($state)),
                Infolists\Components\TextEntry::make('decision')->label('OpenAI decision')->placeholder('—'),
                Infolists\Components\TextEntry::make('reason_code')->label('Reason')->formatStateUsing(fn (?string $state) => OpenAiEditor::REASONS[$state] ?? $state),
                Infolists\Components\TextEntry::make('reason')->label('Details')->placeholder('—')->columnSpanFull(),
                Infolists\Components\TextEntry::make('second_opinion')->label('Second opinion')->placeholder('Not needed: the first check was sure')->columnSpanFull(),
                Infolists\Components\TextEntry::make('model'),
                Infolists\Components\TextEntry::make('calls')->label('OpenAI calls'),
                Infolists\Components\TextEntry::make('searches')->label('SearXNG searches'),
                Infolists\Components\TextEntry::make('usd')->label('Estimated cost')->formatStateUsing(fn ($state) => '$' . number_format((float) $state, 4)),
                Infolists\Components\TextEntry::make('prompt_tokens')->label('Input tokens')->numeric(),
                Infolists\Components\TextEntry::make('completion_tokens')->label('Output tokens')->numeric(),
                Infolists\Components\TextEntry::make('duration_ms')->label('Processing time')->formatStateUsing(fn ($state) => number_format($state / 1000, 1) . ' s'),
                Infolists\Components\TextEntry::make('created_at')->label('Reviewed')->formatStateUsing(fn ($state) => $state?->setTimezone('America/New_York')->format('M j, Y g:i A T')),
                Infolists\Components\TextEntry::make('priority_reasons')->label('Priority')->formatStateUsing(fn ($state) => is_array($state) && $state ? implode(', ', $state) : (string) ($state ?: 'not a priority article'))->columnSpanFull(),
            ]),
            Infolists\Components\Section::make('Changes (local draft → after the editor)')->schema([
                Infolists\Components\TextEntry::make('diff')->hiddenLabel()->html()
                    ->state(function (EditorReview $r) {
                        if (! $r->corrected) {
                            return '<em>No text was changed.</em>';
                        }
                        $out = '';
                        foreach (\App\Services\SourceEditor::FIELDS as $f) {
                            $a = (string) ($r->original[$f] ?? '');
                            $b = (string) ($r->corrected[$f] ?? '');
                            if ($a !== $b) {
                                $out .= '<h4 style="font-weight:600;margin:.8rem 0 .3rem">' . e(ucfirst(str_replace('_', ' ', $f))) . '</h4><div style="line-height:1.7;white-space:pre-wrap">' . TextDiff::html($a, $b) . '</div>';
                            }
                        }

                        return $out ?: '<em>No text was changed.</em>';
                    }),
            ]),
            Infolists\Components\Section::make('Corrections, reasons and evidence')->schema([
                Infolists\Components\TextEntry::make('edits')->label('Applied')->html()
                    ->state(fn (EditorReview $r) => $list($r->edits, fn ($e) => '<strong>' . e($e['type'] ?? 'fact') . ' · ' . e($e['field'] ?? '') . '</strong>' . (filled($e['by'] ?? null) ? ' <span style="color:#6b7280">(' . e($e['by']) . ')</span>' : '') . ': “' . e($e['before'] ?? '') . '” → “' . e($e['after'] ?? '') . '”'
                        . '<br><span style="color:#6b7280">Reason: ' . e($e['reason'] ?? '—') . '</span>'
                        . (filled($e['quote'] ?? null) ? '<br><span style="color:#6b7280">Evidence: “' . e($e['quote']) . '”' . (filled($e['source'] ?? null) ? ' — ' . e($e['source']) : '') . '</span>' : ''))),
                Infolists\Components\TextEntry::make('dropped')->label('Rejected corrections')->html()
                    ->state(fn (EditorReview $r) => $list($r->dropped, fn ($e) => e(($e['type'] ?? 'fact') . ' · ' . ($e['field'] ?? '')) . ': “' . e($e['before'] ?? '') . '” → “' . e($e['after'] ?? '') . '” — <strong>' . e($e['why'] ?? '') . '</strong>')),
                Infolists\Components\TextEntry::make('concerns')->label('Unresolved concerns (sent back to Ollama)')->html()
                    ->state(fn (EditorReview $r) => $list($r->concerns, fn ($c) => '“' . e($c['claim'] ?? '') . '”: ' . e($c['problem'] ?? ''))),
            ]),
            Infolists\Components\Section::make('Research and sources')->schema([
                Infolists\Components\TextEntry::make('search_requests')->label('Additional searches')->html()
                    ->state(fn (EditorReview $r) => $list($r->search_requests, fn ($q) => '<strong>' . e($q['query'] ?? '') . '</strong> (' . e($q['preferred_source_type'] ?? 'any') . ', ' . e($q['date_range'] ?? 'any') . ')'
                        . '<br><span style="color:#6b7280">To verify: ' . e($q['claim'] ?? '') . ' — ' . e($q['reason'] ?? '') . (isset($q['results']) ? ' · ' . (int) $q['results'] . ' results, ' . (int) ($q['used'] ?? 0) . ' used' : '') . (filled($q['note'] ?? null) ? ' · ' . e($q['note']) : '') . '</span>')),
                Infolists\Components\TextEntry::make('sources')->label('Sources consulted')->html()
                    ->state(fn (EditorReview $r) => $list($r->sources, fn ($s) => e($s['name'] ?? '') . ' — <a href="' . e($s['url'] ?? '') . '" target="_blank" rel="noopener noreferrer" style="text-decoration:underline">' . e(\Illuminate\Support\Str::limit($s['url'] ?? '', 90)) . '</a>'
                        . (filled($s['published_at'] ?? null) ? ' · published ' . e($s['published_at']) : '') . (filled($s['modified_at'] ?? null) ? ' · updated ' . e($s['modified_at']) : '')
                        . (filled($s['added_by_search'] ?? null) ? ' · <em>found by search</em>' : '') . (! empty($s['instructions_removed']) ? ' · ' . (int) $s['instructions_removed'] . ' embedded instruction(s) removed' : ''))),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEditorReviews::route('/'),
            'view' => Pages\ViewEditorReview::route('/{record}'),
        ];
    }
}
