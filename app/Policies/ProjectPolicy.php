<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

/**
 * Titik tunggal otorisasi proyek.
 *
 * MVP satu pengguna lokal tanpa login: semua aksi diizinkan, dan batas keamanannya adalah akses jaringan
 * (Laravel & vision hanya di 127.0.0.1). Bila kelak ada akun, cukup ubah kelas ini untuk mencocokkan
 * `owner_id`; semua route proyek wajib memakai middleware `can:<aksi>,project` (dijaga test).
 */
class ProjectPolicy
{
    public function view(?User $user, Project $project): bool
    {
        return true;
    }

    public function update(?User $user, Project $project): bool
    {
        return true;
    }

    public function delete(?User $user, Project $project): bool
    {
        return true;
    }

    public function export(?User $user, Project $project): bool
    {
        return true;
    }
}
