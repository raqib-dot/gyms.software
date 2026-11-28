<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Models\User;
use Tests\TestCase;

class UserFullNameAttributeTest extends TestCase
{
    #[Test]
    public function it_never_returns_null_for_full_name(): void
    {
        $user = new User([
            'first_name' => null,
            'last_name' => null,
            'name' => null,
            'email' => null,
        ]);

        $this->assertIsString($user->full_name);
        $this->assertNotSame('', $user->full_name);
    }

    #[Test]
    public function it_prefers_first_and_last_name_when_available(): void
    {
        $user = new User([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'name' => 'Ignored',
        ]);

        $this->assertSame('Ada Lovelace', $user->full_name);
    }

    #[Test]
    public function it_falls_back_to_name_when_first_and_last_missing(): void
    {
        $user = new User([
            'first_name' => null,
            'last_name' => null,
            'name' => 'Single Name',
        ]);

        $this->assertSame('Single Name', $user->full_name);
    }
}
