<?php
namespace Database\Factories;
use App\Models\Merchant;
use Illuminate\Database\Eloquent\Factories\Factory;
class ProductFactory extends Factory { public function definition(): array { return ['tenant_id'=>Merchant::factory(),'name'=>fake()->words(2,true),'price'=>fake()->randomFloat(2,10,1000)]; } }
