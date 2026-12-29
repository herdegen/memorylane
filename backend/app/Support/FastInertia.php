<?php

namespace App\Support;

use Illuminate\Contracts\Support\Arrayable;
use Inertia\Response;
use Inertia\ResponseFactory;

/** Inertia::render() du site : les grosses données partent d'un bloc (cf. ReadyProps). */
class FastInertia extends ResponseFactory
{
    public function render($component, $props = []): Response
    {
        if ($props instanceof Arrayable) {
            $props = $props->toArray();
        }
        if (is_array($props)) {
            foreach ($props as $key => $value) {
                // En fonction : rien n'est calculé si la page ne demande pas cette donnée.
                if (is_string($key) && (is_array($value) || $value instanceof Arrayable)) {
                    $props[$key] = fn () => ReadyProps::from($value);
                } elseif (is_string($key) && $value instanceof \Closure) {
                    $props[$key] = fn () => ReadyProps::from(app()->call($value));
                }
            }
        }

        return parent::render($component, $props);
    }
}
