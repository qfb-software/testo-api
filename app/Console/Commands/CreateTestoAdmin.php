<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('testo:make-admin {email?}')]
#[Description('İlk Testo yönetici hesabını güvenli biçimde oluşturur veya günceller.')]
class CreateTestoAdmin extends Command
{
    public function handle(): int
    {
        $email = Str::lower(trim((string) ($this->argument('email') ?: $this->ask('Yönetici e-postası'))));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Geçerli bir e-posta girin.');
            return self::FAILURE;
        }
        $name = trim((string) $this->ask('Yönetici adı'));
        $password = (string) $this->secret('En az 12 karakterli şifre');
        if (mb_strlen($password) < 12) {
            $this->error('Şifre en az 12 karakter olmalı.');
            return self::FAILURE;
        }
        $user = User::updateOrCreate(['email' => $email], [
            'name' => $name ?: 'Testo Yöneticisi',
            'password' => $password,
            'role' => 'super_admin',
        ]);
        $user->tokens()->delete();
        $this->info("Yönetici hesabı hazır: {$email}");
        return self::SUCCESS;
    }
}
