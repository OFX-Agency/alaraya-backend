<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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

    /**
     * Message for an unexpected error, safe to send to the browser.
     *
     * Validation and HTTP errors (403, 404, ...) are rethrown so Laravel answers
     * with their real status and message instead of a 500. Anything else is
     * logged; its raw message (SQL, file paths) is only shown when APP_DEBUG is on.
     */
    protected function safeError(\Throwable $e): string
    {
        if ($e instanceof ValidationException || $e instanceof HttpExceptionInterface) {
            throw $e;
        }
        // A unique rule in the database refused the change (e.g. a second car or a second
        // active receipt for the same bill, saved by someone else at the same moment).
        if ($e instanceof \Illuminate\Database\UniqueConstraintViolationException) {
            abort(409, 'تم حفظ هذا السجل بالفعل بواسطة مستخدم آخر. حدّث الصفحة وحاول مرة أخرى.');
        }
        report($e);

        return config('app.debug') ? $e->getMessage() : 'حدث خطأ غير متوقع. حاول مرة أخرى أو تواصل مع الدعم.';
    }

    /** Page size from ?per_page, kept between 1 and 100 so one request cannot ask for everything. */
    protected function perPage(\Illuminate\Http\Request $request, int $default = 20): int
    {
        return min(max((int) $request->query('per_page', $default), 1), 100);
    }

    /** The paging details the list pages show (page X of Y, total). */
    protected function pageMeta(\Illuminate\Contracts\Pagination\LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }

    /** Escape % and _ so a search term is matched literally inside LIKE. */
    protected function likeTerm(string $term): string
    {
        return '%'.addcslashes(trim($term), '%_\\').'%';
    }
}
