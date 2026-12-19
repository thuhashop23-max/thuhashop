<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SuccessShowcaseItem extends Model
{
    public const CATEGORY_TESTIMONIAL = 'testimonial';
    public const CATEGORY_REVIEW = 'review';
    public const CATEGORY_RESULT = 'result';

    public const CATEGORIES = [
        self::CATEGORY_TESTIMONIAL,
        self::CATEGORY_REVIEW,
        self::CATEGORY_RESULT,
    ];

    protected $fillable = [
        'category',
        'title',
        'subtitle',
        'badge',
        'image_url',
        'video_url',
        'quote',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static bool $tableEnsured = false;

    public static function booted(): void
    {
        static::saved(function (): void {
            Cache::forget('public_success_showcase_v1');
        });

        static::deleted(function (): void {
            Cache::forget('public_success_showcase_v1');
        });
    }

    public static function ensureTableAndSeedDefaults(): void
    {
        if (self::$tableEnsured) {
            return;
        }
        self::$tableEnsured = true;

        if (! Schema::hasTable('success_showcase_items')) {
            Schema::create('success_showcase_items', function (Blueprint $table) {
                $table->id();
                $table->string('category', 30)->index();
                $table->string('title', 255);
                $table->string('subtitle', 255)->nullable();
                $table->string('badge', 120)->nullable();
                $table->string('image_url', 500)->nullable();
                $table->string('video_url', 500)->nullable();
                $table->text('quote')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (self::count() === 0) {
            $defaults = [
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'তাহসিন তাহ',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 23',
                    'image_url' => '/storage/home-media/2026/01/614948397_1193905102890057_7597575098728067428_n.jpg',
                    'sort_order' => 1,
                ],
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'নওশিন জাহান',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 27',
                    'image_url' => '/storage/home-media/2026/01/613537609_1193905152890052_6601593178459891654_n.jpg',
                    'sort_order' => 2,
                ],
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'নিশাত তাসনিম মাইশা',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 28',
                    'image_url' => '/storage/home-media/2026/01/614532807_1193905099556724_6986124548256865007_n.jpg',
                    'sort_order' => 3,
                ],
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'আনিকা বুশরা',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 30',
                    'image_url' => '/storage/home-media/2026/01/612615150_1193905189556715_2335872542468934930_n.jpg',
                    'sort_order' => 4,
                ],
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'ইত্তেসাম আজাদ উৎস',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 37',
                    'image_url' => '/storage/home-media/2026/01/613150831_1193905162890051_8683833089673600858_n1.jpg',
                    'sort_order' => 5,
                ],
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'সানজিদা কাওসার',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 42',
                    'image_url' => '/storage/home-media/2026/01/612535513_1193905196223381_7589993871173636954_n2.jpg',
                    'sort_order' => 6,
                ],
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'নাফসান',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 58',
                    'image_url' => '/storage/home-media/2026/01/1.jpg',
                    'sort_order' => 7,
                ],
                [
                    'category' => self::CATEGORY_RESULT,
                    'title' => 'Rayeem',
                    'subtitle' => 'Dhaka Medical College • Session: 2025-26',
                    'badge' => 'Merit Position - 59',
                    'image_url' => '/storage/home-media/2026/01/2.jpg',
                    'sort_order' => 8,
                ],
            ];

            foreach ($defaults as $row) {
                self::create(array_merge($row, ['is_active' => true]));
            }
        }
    }
}
