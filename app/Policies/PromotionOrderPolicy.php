<?php

namespace App\Policies;

use App\Models\PromotionOrder;
use App\Models\User;

/**
 * Authorizes author-scoped operations on PromotionOrder models.
 */
class PromotionOrderPolicy
{
    /**
     * Determine whether the user can list their own promotion orders and plans.
     */
    public function viewAny(User $user): bool
    {
        return $user->isAuthor();
    }

    /**
     * Determine whether the user can view the given promotion order.
     */
    public function view(User $user, PromotionOrder $order): bool
    {
        return $user->isAuthor() && $order->user_id === $user->id;
    }

    /**
     * Determine whether the user can initiate a promotion checkout.
     */
    public function create(User $user): bool
    {
        return $user->isAuthor();
    }

    /**
     * Determine whether the user can confirm payment for the given promotion order.
     */
    public function confirm(User $user, PromotionOrder $order): bool
    {
        return $user->isAuthor() && $order->user_id === $user->id;
    }

    /**
     * Determine whether the user can cancel the given pending promotion order.
     */
    public function cancel(User $user, PromotionOrder $order): bool
    {
        return $user->isAuthor() && $order->user_id === $user->id;
    }
}
