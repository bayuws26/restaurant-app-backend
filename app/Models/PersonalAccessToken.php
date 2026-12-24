<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /**
     * Flag internal agar hanya middleware CheckTokenIdleTimeout yang boleh meng-update last_used_at
     */
    public bool $allowLastUsedUpdate = false;

    /**
     * Cegah Sanctum menjalankan query UPDATE last_used_at otomatis di setiap request API.
     */
    public function save(array $options = [])
    {
        if (
            $this->exists &&
            !$this->allowLastUsedUpdate &&
            $this->isDirty('last_used_at') &&
            count($this->getDirty()) === 1
        ) {
            return true;
        }

        return parent::save($options);
    }
}