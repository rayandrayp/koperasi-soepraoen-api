<?php

namespace App\Validation;

use Closure;
use Illuminate\Validation\Rules\Password;

/**
 * Aturan password yang dipilih pengguna sendiri. NRP diketahui banyak orang, jadi password tidak boleh
 * memuatnya atau berupa kata umum yang ditambah angka (mis. "password123").
 */
final class PasswordRules
{
    /** Username yang lebih pendek dari ini kebetulan mudah muncul di password. */
    private const MIN_USERNAME_LENGTH = 4;

    /** Dibandingkan dengan huruf-huruf di password setelah angka dan tanda baca dibuang. */
    private const COMMON_WORDS = [
        'a', 'aa', 'aaa', 'ab', 'abc', 'abcd', 'abcde', 'abcdef', 'abcdefg', 'abcdefgh',
        'qwe', 'qwer', 'qwert', 'qwerty', 'qwertyuiop', 'asd', 'asdf', 'asdfgh', 'asdfghjkl', 'zxc', 'zxcvbn', 'zxcvbnm', 'qaz', 'qazwsx',
        'pass', 'passw', 'password', 'sandi', 'katasandi', 'rahasia', 'admin', 'administrator', 'user', 'login', 'masuk', 'test', 'coba',
        'welcome', 'letmein', 'iloveyou', 'monkey', 'dragon', 'master', 'superman',
        'koperasi', 'anggota', 'kasir', 'toko', 'puskopad', 'usipa', 'simrs', 'soepraoen', 'supraoen', 'koperasisoepraoen', 'rssoepraoen',
        'rumahsakit', 'tni', 'tniad', 'kesdam', 'brawijaya',
        'indonesia', 'merdeka', 'garuda', 'pancasila', 'malang', 'arema', 'surabaya', 'jakarta',
        'sayang', 'sayangku', 'cinta', 'cintaku', 'bismillah', 'alhamdulillah', 'selamat', 'semangat', 'keluarga',
    ];

    /**
     * @return array<int, mixed>
     */
    public static function chosen(string $username): array
    {
        return ['required', 'string', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers(),
            function (string $attribute, mixed $value, Closure $fail) use ($username) {
                if (! is_string($value)) {
                    return;
                }

                $username = self::keep('a-z0-9', $username);

                if (strlen($username) >= self::MIN_USERNAME_LENGTH && str_contains(self::keep('a-z0-9', $value), $username)) {
                    $fail('Password tidak boleh memuat NRP atau username Anda.');
                } elseif (in_array(self::keep('a-z', $value), self::COMMON_WORDS, true)) {
                    $fail('Password terlalu umum dan mudah ditebak. Pakai gabungan beberapa kata dan angka.');
                }
            },
        ];
    }

    private static function keep(string $characters, string $value): string
    {
        return (string) preg_replace("/[^{$characters}]/", '', strtolower($value));
    }
}
