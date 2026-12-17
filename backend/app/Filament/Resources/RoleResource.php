<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Models\Role;
use App\Support\Permissions;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Rôles paramétrables : un nom et des droits cochés, donnés ensuite à des
 * comptes (Utilisateurs → Rôle). Les droits ne valent que sur ce que le
 * compte voit déjà ; comptes, cercles et réglages restent à l'admin.
 */
class RoleResource extends Resource
{
    use \App\Filament\Concerns\AdminOnly;

    protected static ?string $model = Role::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationLabel = 'Rôles';

    protected static ?string $modelLabel = 'rôle';

    protected static ?string $pluralModelLabel = 'rôles';

    public static function form(Schema $schema): Schema
    {
        $sections = [];
        foreach (Permissions::GROUPS as $group => $labels) {
            $sections[] = Section::make($group)->schema([
                // Un champ par groupe, réunis dans `permissions` à l'enregistrement.
                CheckboxList::make('perm_'.md5($group))
                    ->hiddenLabel()
                    ->options($labels)
                    ->bulkToggleable()
                    ->afterStateHydrated(fn (CheckboxList $component, ?Role $record) => $component->state(
                        array_values(array_intersect(array_keys($labels), (array) $record?->permissions))
                    ))
                    ->dehydrated(false),
            ]);
        }

        return $schema->components([
            Section::make()->schema([
                TextInput::make('name')->label('Nom')->required()->maxLength(80)->unique(ignoreRecord: true),
                TextInput::make('description')->label('À quoi il sert')->maxLength(255),
            ])->columns(2),
            ...$sections,
        ])->columns(1);
    }

    /** Droits cochés dans les groupes du formulaire. */
    public static function collectPermissions(array $state): array
    {
        $chosen = [];
        foreach (array_keys(Permissions::GROUPS) as $group) {
            $chosen = array_merge($chosen, (array) ($state['perm_'.md5($group)] ?? []));
        }

        return array_values(array_intersect(Permissions::all(), $chosen));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nom')->weight('bold')->description(fn (Role $r) => $r->description),
                TextColumn::make('permissions')->label('Droits')
                    ->formatStateUsing(fn ($state, Role $record) => count((array) $record->permissions).' / '.count(Permissions::all())),
                TextColumn::make('users_count')->label('Comptes')->counts('users')->badge(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->modalDescription('Les comptes qui l’ont redeviennent de simples membres.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }
}
