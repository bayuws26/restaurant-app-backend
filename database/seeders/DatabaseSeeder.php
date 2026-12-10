<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Menu;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Buat 4 Akun Staf sesuai Role
        $users = [
            [
                'name' => 'Siti Waitress',
                'email' => 'waitress@resto.com',
                'password' => Hash::make('password123'),
                'role' => 'waitress',
            ],
            [
                'name' => 'Budi Chef',
                'email' => 'chef@resto.com',
                'password' => Hash::make('password123'),
                'role' => 'chef',
            ],
            [
                'name' => 'Ayu Cashier',
                'email' => 'cashier@resto.com',
                'password' => Hash::make('password123'),
                'role' => 'cashier',
            ],
            [
                'name' => 'Hendra Manager',
                'email' => 'manager@resto.com',
                'password' => Hash::make('password123'),
                'role' => 'manager',
            ],
        ];

        foreach ($users as $user) {
            User::create($user);
        }

        // 2. Buat Kategori Menu
        $makanan = Category::create(['name' => 'Makanan Utama', 'description' => 'Hidangan berat khas rumah makan']);
        $minuman = Category::create(['name' => 'Minuman', 'description' => 'Minuman dingin dan hangat']);
        $snack = Category::create(['name' => 'Camilan', 'description' => 'Hidangan pembuka dan penutup']);

        // 3. Buat Daftar Menu
        $menus = [
            ['category_id' => $makanan->id, 'name' => 'Nasi Goreng Spesial', 'description' => 'Nasi goreng dengan ayam, telur, dan acar', 'price' => 28000],
            ['category_id' => $makanan->id, 'name' => 'Ayam Bakar Madu', 'description' => 'Ayam bakar bumbu madu lengkap dengan nasi & sambal', 'price' => 35000],
            ['category_id' => $makanan->id, 'name' => 'Soto Ayam Lamongan', 'description' => 'Soto ayam kuah kuning dengan koya gurih', 'price' => 24000],
            ['category_id' => $minuman->id, 'name' => 'Es Teh Manis', 'description' => 'Teh melati segar dengan es batu', 'price' => 6000],
            ['category_id' => $minuman->id, 'name' => 'Jus Alpukat', 'description' => 'Jus alpukat segar dengan susu cokelat', 'price' => 15000],
            ['category_id' => $snack->id, 'name' => 'Pisang Goreng Keju', 'description' => 'Pisang kepok goreng tabur keju & meses', 'price' => 16000],
        ];

        foreach ($menus as $menu) {
            Menu::create($menu);
        }

        // 4. Buat 8 Meja Rumah Makan
        for ($i = 1; $i <= 8; $i++) {
            RestaurantTable::create([
                'table_number' => 'T-' . str_pad($i, 2, '0', STR_PAD_LEFT),
                'capacity' => $i <= 4 ? 2 : 4, // Meja 1-4 kapasitas 2 orang, Meja 5-8 kapasitas 4 orang
                'status' => 'available',
            ]);
        }
    }
}