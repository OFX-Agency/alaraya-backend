<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    /**
     * Refuse to delete a record that other records still use. Deleting it would
     * either fail at the database or cascade and erase that history.
     *
     * @param  array<string, bool>  $usages  Arabic label of the dependent data => whether it exists
     */
    protected function refuseIfInUse(array $usages): ?JsonResponse
    {
        $used = array_keys(array_filter($usages));
        if ($used === []) {
            return null;
        }

        return response()->json([
            'message' => 'لا يمكن الحذف لأن هذا السجل مستخدم في: '.implode('، ', $used).'.',
            'used_in' => $used,
        ], 409);
    }
}
