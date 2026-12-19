<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'slug',
        'status',
        'layout_type',
        'blocks',
        'custom_css',
        'meta_title',
        'meta_description',
        'is_system',
    ];

    protected $casts = [
        'blocks' => 'array',
        'is_system' => 'boolean',
    ];

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    /**
     * Default home page block template matching current design
     */
    public static function defaultHomeBlocks(): array
    {
        return [
            [
                'id' => 'home_hero_carousel_1',
                'type' => 'home_hero_carousel',
                'title' => 'Hero Banner Carousel',
                'settings' => [
                    'slides' => [
                        [
                            'id' => 'slide-1',
                            'image' => '/storage/home-media/2026/02/banner3.png',
                            'alt' => 'EdGenie Medical & Varsity Admission Programs',
                            'link' => '/courses',
                        ],
                        [
                            'id' => 'slide-2',
                            'image' => '/storage/home-media/2026/02/banner_1.png',
                            'alt' => 'EdGenie HSC Academic to Admission Programs',
                            'link' => '/courses',
                        ],
                        [
                            'id' => 'slide-3',
                            'image' => '/storage/home-media/2026/10/WhatsApp-Image-2026-10-10-at-1.51.31-PM.jpeg',
                            'alt' => 'EdGenie Special Admission Batch',
                            'link' => '/courses',
                        ],
                    ],
                ],
            ],
            [
                'id' => 'home_bento_showcase_1',
                'type' => 'home_bento_showcase',
                'title' => 'Bento Wing Showcase',
                'settings' => [
                    'medicalBadge' => 'সবচেয়ে জনপ্রিয় • Medical Wing',
                    'medicalTitle' => 'মেডিকেল ও প্রি-মেডিকেল অ্যাডমিশন',
                    'medicalDesc' => 'Full Course 2026, Pre-Medical 2027, 2nd Timer, GKE ও Comeback ব্যাচ—DMC টপার মেন্টরদের সরাসরি গাইডলাইনে পূর্ণাঙ্গ প্রস্তুতি।',
                    'medicalCta' => 'মেডিকেল ব্যাচ দেখুন',
                    'varsityTitle' => 'ভার্সিটি ক Master Solving ও প্রশ্নব্যাংক',
                    'varsityDesc' => 'অধ্যায়ভিত্তিক বিগত বছরের প্রশ্ন সমাধান ও মডেল টেস্ট ব্যাচ',
                    'varsityLink' => '/courses?search=Varsity',
                    'hscTitle' => 'HSC একাডেমিক ও মেন্টরশিপ',
                    'hscDesc' => 'সাইকেল ব্যাচ, ফাইনাল রিভিশন প্রোগ্রাম (FRP) ও বোর্ড থেকে এডমিশন ফাউন্ডেশন',
                    'examTitle' => 'অনলাইন MCQ এক্সাম হাব',
                    'examDesc' => '৭৪,৫০০+ প্রশ্ন, তাৎক্ষণিক রেজাল্ট, সঠিক উত্তরের ব্যাখ্যা ও লাইভ মেরিট লিস্ট',
                    'examBadge' => '১,৬৮৫+ এক্সাম',
                    'examLink' => '/student/exams',
                ],
            ],
            [
                'id' => 'home_programs_tabs_1',
                'type' => 'home_programs_tabs',
                'title' => 'Tabbed Programs Showcase',
                'settings' => [
                    'badge' => 'EdGenie Programs',
                    'headingBefore' => 'আমাদের জনপ্রিয়',
                    'headingHighlight' => 'প্রোগ্রামসমূহ',
                    'browseBtnText' => 'সকল কোর্স ও ব্যাচ দেখুন',
                    'browseBtnLink' => '/courses',
                ],
            ],
            [
                'id' => 'home_success_showcase_1',
                'type' => 'home_success_showcase',
                'title' => 'সাফল্যের সংক্ষিপ্ত চিত্র',
                'settings' => [],
            ],
            [
                'id' => 'home_stats_cta_1',
                'type' => 'home_stats_cta',
                'title' => 'EdGenie Stats & Join Now',
                'settings' => [
                    'badge' => 'EdGenie - HSC Academic, Medical and admission platform',
                    'title' => 'স্বপ্নের মেডিকেল ও ভার্সিটি প্রস্তুতি শুরু হোক আজই',
                    'stat1' => '১১,০০০+ শিক্ষার্থী',
                    'stat2' => '৩,৩০০+ রেকর্ডেড ও লাইভ লেকচার',
                    'stat3' => '১,৬৮৫+ মডেল টেস্ট ও ৭৪,০০০+ MCQ',
                    'primaryBtnText' => 'Join Now',
                    'primaryBtnLink' => '/login',
                    'secondaryBtnText' => 'কোর্সগুলো দেখুন',
                    'secondaryBtnLink' => '/courses',
                ],
            ],
        ];
    }

    /**
     * Default courses page block template
     */
    public static function defaultCoursesBlocks(): array
    {
        $categories = Category::whereNotIn('slug', ['free-courses', 'paid-courses'])->get();

        $tabs = [
            [
                'id' => 'tab_all',
                'label' => 'All Courses',
                'type' => 'category',
                'categorySlug' => 'all',
            ]
        ];

        $selectedSlugs = [];
        foreach ($categories as $cat) {
            $selectedSlugs[] = $cat->slug;
            $tabs[] = [
                'id' => 'tab_' . $cat->slug,
                'label' => $cat->name,
                'type' => 'category',
                'categorySlug' => $cat->slug,
            ];
        }

        return [
            [
                'id' => 'block_hero_courses',
                'type' => 'cta_banner',
                'title' => 'Courses Page Banner',
                'settings' => [
                    'badge' => 'Course Catalog & Subjects',
                    'title' => 'All Courses',
                    'subtitle' => 'Choose the right course to achieve your goals. Comprehensive preparation with experienced mentors.',
                    'bgColor' => 'sky',
                    'buttonText' => '',
                    'buttonLink' => '',
                ]
            ],
            [
                'id' => 'block_course_tabs_courses',
                'type' => 'course_tabs',
                'title' => 'Courses Grid & Category Tabs',
                'settings' => [
                    'headingTag' => 'Courses',
                    'headingTitle' => 'All Courses by Category',
                    'limit' => 12,
                    'showAllTab' => true,
                    'allTabLabel' => 'All Courses',
                    'selectedCategorySlugs' => $selectedSlugs,
                    'tabs' => $tabs,
                    'dynamicCategories' => false,
                ]
            ]
        ];
    }

    /**
     * Default blocks for an individual category page
     */
    public static function defaultCategoryBlocks(Category $category): array
    {
        return [
            [
                'id' => 'block_hero_' . $category->slug,
                'type' => 'cta_banner',
                'title' => $category->name . ' Banner',
                'settings' => [
                    'badge' => 'Subject Courses',
                    'title' => $category->name,
                    'subtitle' => $category->description ?? ('Explore all premium live and recorded courses for ' . $category->name . '.'),
                    'bgColor' => 'indigo',
                    'buttonText' => 'View All Courses',
                    'buttonLink' => '/courses',
                ]
            ],
            [
                'id' => 'block_tabs_' . $category->slug,
                'type' => 'course_tabs',
                'title' => $category->name . ' Courses Grid',
                'settings' => [
                    'headingTag' => 'Course Catalog',
                    'headingTitle' => 'Courses in ' . $category->name,
                    'limit' => 12,
                    'showAllTab' => false,
                    'selectedCategorySlugs' => [$category->slug],
                    'tabs' => [
                        [
                            'id' => 'tab_' . $category->slug,
                            'label' => $category->name,
                            'type' => 'category',
                            'categorySlug' => $category->slug,
                        ]
                    ],
                    'dynamicCategories' => false,
                ]
            ]
        ];
    }

    /**
     * Sync all database categories into individual editable pages in the pages list.
     */
    public static function syncCategoryPages(): array
    {
        $categories = Category::whereNotIn('slug', ['free-courses', 'paid-courses'])->get();
        $synced = [];

        foreach ($categories as $category) {
            $slug = 'category-' . $category->slug;
            $page = static::firstOrCreate(
                ['slug' => $slug],
                [
                    'title' => $category->name,
                    'status' => 'published',
                    'layout_type' => 'category',
                    'is_system' => false,
                    'meta_title' => $category->name . ' - EdGenie',
                    'meta_description' => $category->description ?? ($category->name . ' courses and materials.'),
                    'blocks' => static::defaultCategoryBlocks($category),
                ]
            );

            $synced[] = $page;
        }

        // Also ensure system Courses page exists
        static::firstOrCreate(
            ['slug' => 'courses'],
            [
                'title' => 'All Courses',
                'status' => 'published',
                'layout_type' => 'builder',
                'is_system' => true,
                'meta_title' => 'All Courses - EdGenie',
                'meta_description' => 'Browse all subject-based preparation courses.',
                'blocks' => static::defaultCoursesBlocks(),
            ]
        );

        return $synced;
    }
}
