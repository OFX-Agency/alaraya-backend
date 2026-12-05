<?php

namespace App\Policies;

use App\Models\ShipOrderData;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may see and change a ship order (and everything hanging off it: operating
 * order, bills, receipts, driver additions, reports).
 *
 * Admins and holders of the area's "view_any …" permission see every order; everyone
 * else only orders linked to one of their treasuries (ShipOrderData::scopeVisibleTo,
 * which lists use as well).
 */
class ShipOrderDataPolicy
{
    public const DENIED = 'ليس لديك صلاحية على هذا الأمر.';

    /** @param  string  $permission  the area's "view_any …" permission (orders, bills, operating orders, reports) */
    public function view(User $user, ShipOrderData $order, string $permission = 'view_any ship_order_data'): Response
    {
        return ShipOrderData::query()->visibleTo($user, $permission)->whereKey($order->getKey())->exists()
            ? Response::allow()
            : Response::deny(self::DENIED);
    }

    /** Admin, or "delete ship_order_data" (granted to مدير حسابات) on an order the user can see. */
    public function delete(User $user, ShipOrderData $order): Response
    {
        if ($user->hasRole('admin')) {
            return Response::allow();
        }
        if (! $user->can('delete ship_order_data')) {
            return Response::deny('ليس لديك صلاحية لحذف الأوامر.');
        }

        return $this->view($user, $order);
    }
}
