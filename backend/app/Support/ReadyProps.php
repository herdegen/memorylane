<?php

namespace App\Support;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Responsable;
use Inertia\ProvidesInertiaProperties;
use Inertia\ProvidesInertiaProperty;
use JsonSerializable;

/**
 * Grosses données d'une page, déjà prêtes à partir en JSON.
 *
 * Inertia repasse sur chaque valeur, à toutes les profondeurs, pour y chercher
 * ses propres types : 5 s pour l'annuaire de dix mille personnes, 2,5 s pour un
 * album de 800 photos. Ici on convertit d'un coup (mêmes règles : toArray, puis
 * jsonSerialize) et on lui remet un bloc fermé, encodé tel quel. Dès qu'un type
 * propre à Inertia se trouve dedans, on le laisse faire.
 */
final class ReadyProps implements JsonSerializable
{
    /** En dessous, le parcours d'Inertia ne se sent pas. */
    private const WORTH_IT = 1000;

    private function __construct(private readonly array $data) {}

    public function jsonSerialize(): array
    {
        return $this->data;
    }

    /** Données converties, ou la valeur d'origine si Inertia doit s'en occuper. */
    public static function from(mixed $value): mixed
    {
        if (! is_array($value) && ! $value instanceof Arrayable) {
            return $value;
        }
        $count = 0;
        try {
            $data = self::convert($value, $count);
        } catch (NotReadyException) {
            return $value;
        }
        if (! is_array($data) || $count < self::WORTH_IT) {
            return $data;
        }
        $ready = new self($data);

        // Inertia déplie un JsonSerializable une fois : le premier rend le
        // second, qu'il garde tel quel jusqu'à l'encodage.
        return new class($ready) implements JsonSerializable
        {
            public function __construct(private readonly ReadyProps $ready) {}

            public function jsonSerialize(): ReadyProps
            {
                return $this->ready;
            }
        };
    }

    private static function convert(mixed $value, int &$count): mixed
    {
        $count++;
        if (is_object($value)) {
            if ($value instanceof Closure || is_callable($value) || $value instanceof ProvidesInertiaProperty
                || $value instanceof ProvidesInertiaProperties || $value instanceof Responsable || $value instanceof PromiseInterface
                || str_starts_with($value::class, 'Inertia\\')) {
                throw new NotReadyException;
            }
            if ($value instanceof Arrayable) {
                $value = $value->toArray();
            }
            if ($value instanceof JsonSerializable) {
                $value = $value->jsonSerialize();
            }
        }
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            if (is_array($item) || is_object($item)) {
                $value[$key] = self::convert($item, $count);
            } else {
                $count++;
            }
        }

        return $value;
    }
}
