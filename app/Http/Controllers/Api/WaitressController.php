<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\RestaurantTable;
use Illuminate\Support\Facades\Cache;

class WaitressController extends Controller
{
    /**
     * Endpoint gabungan (bootstrap) untuk halaman Waitress:
     * - categories & menus diambil dari cache (auto-reset saat CRUD oleh Manager)
     * - tables & active_orders_count selalu fresh dari database
     */
    public function init()
    {
        $categories = Cache::remember('categories_all', 3600, function () {
            return Category::orderBy('name')->get(['id', 'name', 'description']);
        });

        $menus = Cache::remember('menus_available_all', 3600, function () {
            return Menu::with('category:id,name')
                ->where('is_available', true)
                ->orderBy('name')
                ->get(['id', 'category_id', 'name', 'description', 'price', 'is_available']);
        });

        // Data dinamis tetap diambil langsung dari database
        $tables = RestaurantTable::orderBy('table_number')
            ->get(['id', 'table_number', 'capacity', 'status']);

        $activeOrdersCount = Order::whereIn('status', ['ordered', 'prepared', 'already_paid'])->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'tables' => $tables,
                'categories' => $categories,
                'menus' => $menus,
                'active_orders_count' => $activeOrdersCount,
            ],
        ]);
    }
}