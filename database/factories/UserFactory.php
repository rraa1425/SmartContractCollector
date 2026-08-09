<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            // Matches the `is_active` column's own database default
            // (see database/migrations/2026_07_31_150000_add_is_active_to_
            // users_table.php: ->default(true)) explicitly, rather than
            // leaving it unset on the in-memory model. Eloquent does not
            // re-fetch DB-applied column defaults after an insert, so a
            // factory-created user's in-memory $user->is_active would
            // otherwise be null (not true) until the row is reloaded from
            // the database. That mismatch is harmless for a real request
            // (the session guard re-fetches the user from the database on
            // every request), but it breaks any test that authenticates
            // with `actingAs($user)`, since that binds the exact in-memory
            // instance to the guard for the rest of the test — null is
            // falsy, so App\Http\Middleware\EnsureUserIsAdmin's is_active
            // check would incorrectly reject a perfectly active admin.
            // Setting it explicitly here keeps the factory's in-memory
            // state consistent with the database's own default.
            'is_active' => true,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
