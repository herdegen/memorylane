<?php

return [
    /*
    | Mode par défaut de l'installation : « family » (arbre généalogique,
    | fiches ouvertes à toute la famille) ou « friends » (réseau tissé par les
    | photos, fiches visibles du seul cercle). Fixé à l'installation ; l'admin
    | peut ensuite créer des cercles de l'un ou l'autre type.
    */
    'default_mode' => env('MEMORYLANE_MODE', 'family') === 'friends' ? 'friends' : 'family',

    // Géocodage Nominatim (OpenStreetMap) : au plus une requête par seconde
    // (politique d'usage). Intervalle minimal entre deux appels, en secondes.
    'nominatim_interval' => 1.1,

    // Géocodage automatique des lieux dès leur saisie (fiche, union, lieu de
    // vie) ou dès que la carte en trouve un pas encore situé : job en file
    // d'attente (GeocodePendingPlaces). Coupé dans les tests, sauf ceux qui
    // le vérifient.
    'geocode_auto' => (bool) env('GEOCODE_AUTO', true),

    // « Dans le temps » (carte) : depuis cette année, la frise passe au mois
    // et les photos géolocalisées où la personne est identifiée deviennent
    // des sorties temporaires (voyages), si elles sont assez loin de chez
    // elle et assez nombreuses dans le mois.
    'timeline' => [
        'monthly_from' => 1990,
        'trip_min_km' => 30,
        // Une seule photo suffit (choix user : une invitée identifiée sur une
        // seule photo du mariage doit y apparaître) ; mesuré le 2026-11-05 :
        // 60 sorties au lieu de 55, toujours lisible.
        'trip_min_photos' => 1,
        // Sources des sorties : moments de vie datés et situés (et les
        // personnes identifiées sur leurs photos), photos où la personne est
        // identifiée, photographe (propriétaire des photos).
        'trip_sources' => ['moments', 'photos', 'photographer'],
        // Photographe : au moins autant de photos le même mois au même endroit.
        'photographer_min_photos' => 3,
    ],

    // Reconnaissance de visages.
    'faces' => [
        // Association automatique d'un visage à une personne (sans humain).
        // Coupée tant que le moteur face-api se trompait (38 % d'erreurs
        // mesurées) ; réactivée avec InsightFace et des seuils stricts.
        'auto_match' => (bool) env('FACES_AUTO_MATCH', false),

        // Moteur : 'faceapi' (navigateur, empreintes 128 dans `embedding`) ou
        // 'insightface' (service docker/faces, empreintes 512 normées dans
        // `embedding_v2`). Les deux colonnes coexistent : retour arrière par
        // simple réglage.
        'engine' => env('FACES_ENGINE', 'faceapi') === 'insightface' ? 'insightface' : 'faceapi',
        'service_url' => env('FACES_SERVICE_URL', 'http://faces:8000'),

        // Seuils (distance euclidienne) calibrés sur nos photos (banc d'essai
        // du 2026-10-11). InsightFace : vecteurs normés, distance 0..2.
        'thresholds' => [
            'faceapi' => ['match' => 0.6, 'auto' => 0.45, 'margin' => 0.0],
            // 'strong' : distance affichée comme 100 % de ressemblance.
            'insightface' => ['match' => 1.25, 'auto' => 1.0, 'margin' => 0.15, 'strong' => 0.75],
        ],
    ],

    // « Qui ressemble à qui ? » (accueil) : chaque jour, une personne de la
    // famille et ceux qui lui ressemblent le plus, d'après le CENTRE de ses
    // visages identifiés (moyenne des empreintes InsightFace normées). Mesuré
    // sur nos photos (2026-12) : frères, sœurs, parents/enfants ≈ 1,03 à
    // 1,15 entre centres ; personnes sans lien ≈ 1,25 et plus.
    'lookalike' => [
        'enabled' => (bool) env('LOOKALIKE_ENABLED', false),
        // Visages fiables minimum pour qu'une personne ait un centre.
        'min_faces' => 3,
        // Distance maximale entre deux centres pour parler de ressemblance.
        'max_distance' => (float) env('LOOKALIKE_MAX_DISTANCE', 1.2),
        // Sosies montrés pour la personne du jour.
        'count' => 3,
    ],

    // Lecture automatique du texte des photos (Tesseract) : classe les
    // documents (lettres tapées, journaux, actes imprimés) et propose leur texte.
    'documents' => [
        'ocr' => env('DOCUMENTS_OCR', true),
        'tesseract' => env('TESSERACT_BINARY', '/usr/bin/tesseract'),
        // PDF : aperçu et pages lisibles (poppler)
        'pdftoppm' => env('PDFTOPPM_BINARY', '/usr/bin/pdftoppm'),
    ],

    // Récap du mois en notification : « admins » (essai) ou « everyone ».
    'recap_push_audience' => env('RECAP_PUSH_AUDIENCE', 'admins'),
];
