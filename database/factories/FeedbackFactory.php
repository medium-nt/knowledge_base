<?php

namespace Database\Factories;

use App\Models\ChatMessage;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Feedback>
 */
class FeedbackFactory extends Factory
{
    public function definition(): array
    {
        return [
            'chat_message_id' => ChatMessage::factory(),
            'user_id' => User::factory(),
            'vote' => -1,
            'comment' => $this->faker->sentence(),
            'triage_status' => Feedback::STATUS_NEW,
            'triaged_by' => null,
            'triaged_at' => null,
        ];
    }

    /**
     * Положительный отзыв (полезно).
     */
    public function upvote(): static
    {
        return $this->state(fn () => ['vote' => 1, 'comment' => null]);
    }

    /**
     * Отработанный триажем отзыв.
     */
    public function resolved(): static
    {
        return $this->state(fn () => [
            'triage_status' => Feedback::STATUS_RESOLVED,
            'triaged_by' => User::factory(),
            'triaged_at' => now(),
        ]);
    }
}
