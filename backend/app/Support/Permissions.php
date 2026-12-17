<?php

namespace App\Support;

/**
 * Droits qu'un rôle peut donner, en plus de ceux de tout membre. Ils ne
 * valent que sur ce que le compte VOIT déjà (ses familles, ses cercles) :
 * un rôle n'ouvre l'accès à rien de nouveau, il permet d'y faire plus.
 *
 * L'administrateur a tout. Restent toujours réservés à l'administrateur :
 * comptes et rôles, cercles, réglages du site, état du système, suppression
 * définitive de fichiers, « se connecter en tant que », import GEDCOM.
 *
 * Ajouter un droit : une entrée ici, puis User::hasPermission('clé') là où
 * il s'applique.
 */
final class Permissions
{
    /** @var array<string, array<string, string>> groupe => [clé => libellé] */
    public const GROUPS = [
        'Contenus' => [
            'stories.edit' => 'Modifier toutes les histoires (et choisir leurs co-auteurs)',
            'stories.delete' => 'Supprimer n’importe quelle histoire',
            'people.delete' => 'Supprimer des fiches de l’arbre',
            'events.delete' => 'Supprimer les moments de la frise ajoutés par d’autres',
            'media.revert' => 'Annuler les modifications faites par d’autres sur les photos',
            'media.analyze' => 'Lancer la recherche de visages sur n’importe quelle photo',
            'comments.moderate' => 'Supprimer les notes et réponses des autres (documents, questions)',
            'tags.manage' => 'Renommer et supprimer les tags',
        ],
        'Invitations' => [
            'invitations.manage' => 'Inviter dans ses familles, et corriger, annuler ou renvoyer toutes leurs invitations (sans limite par jour)',
        ],
        'Outils d’administration' => [
            'admin.albums' => 'Ses albums (ceux dont il est propriétaire)',
            'admin.media' => 'Ses photos et vidéos (celles dont il est propriétaire)',
            'admin.vision' => 'Reconnaissance de visages (photos qu’il voit ; relancer seulement une première détection)',
            'admin.tags' => 'Tags',
            'admin.users' => 'Les comptes qu’il a invités (consultation)',
            'admin.duplicates' => 'Doublons et quasi-doublons (mise à la corbeille)',
            'admin.faces' => 'Vérification des visages (identifications douteuses, en double, par personne)',
            'admin.research' => 'Questions de recherche',
            'admin.tree_history' => 'Historique de l’arbre (annuler une modification)',
            'admin.invitations' => 'Les invitations qu’il a envoyées',
        ],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::GROUPS)));
    }

    /** @return array<string, string> clé => libellé */
    public static function labels(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    /** Droits qui ouvrent l'administration (Filament). */
    public static function backOffice(): array
    {
        return array_values(array_filter(self::all(), fn ($p) => str_starts_with($p, 'admin.')));
    }
}
