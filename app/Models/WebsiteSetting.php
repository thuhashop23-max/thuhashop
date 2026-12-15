<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class WebsiteSetting extends Model
{
    protected $fillable = [
        'site_name',
        'site_tagline',
        'default_language',
        'logo_url',
        'favicon_url',
        'contact_email',
        'contact_phone',
        'primary_color',
        'secondary_color',
        'copyright_text',
        'header_settings',
        'footer_settings',
        'manual_payment_settings',
        'shurjopay_settings',
        'bkash_settings',
        'openai_settings',
        'plyr_settings',
        'mobile_app_settings',
    ];

    protected $hidden = [
        'openai_settings',
        'bkash_settings',
        'shurjopay_settings',
    ];

    protected $casts = [
        'header_settings' => 'array',
        'footer_settings' => 'array',
        'manual_payment_settings' => 'array',
        'shurjopay_settings' => 'array',
        'bkash_settings' => 'array',
        'openai_settings' => 'array',
        'plyr_settings' => 'array',
        'mobile_app_settings' => 'array',
    ];

    public static function defaultMobileAppSettings(): array
    {
        return [
            'android_in_app_checkout' => true,
            'ios_in_app_checkout' => false,
            'min_android_version' => '1.0.0',
            'latest_android_version' => '1.0.0',
            'android_store_url' => 'https://main.thuhashop.com',
            'min_ios_version' => '1.0.0',
            'latest_ios_version' => '1.0.0',
            'ios_store_url' => 'https://main.thuhashop.com',
            'maintenance_mode' => false,
            'maintenance_message' => 'অ্যাপটি বর্তমানে আপডেট হচ্ছে। কিছুক্ষণ পর আবার চেষ্টা করুন।',
            'support_whatsapp' => '',
            'website_url' => 'https://main.thuhashop.com',
        ];
    }

    public function getLogoUrlAttribute($value): ?string
    {
        if (!empty($value)) {
            return $value;
        }

        return $this->header_settings['logo_url'] ?? null;
    }

    public static function defaultHeaderSettings(): array
    {
        return [
            'sticky' => true,
            'show_theme_toggle' => true,
            'show_auth_buttons' => true,
            'logo_url' => null,
            'logo_height' => 44,
            'brand_title' => 'EdGenie',
            'brand_subtitle' => '',
            'announcement_enabled' => false,
            'announcement_text' => '🎉 নতুন ব্যাচে ভর্তি চলছে! এখনই এনরোল করুন।',
            'announcement_link' => '/courses',
            'announcement_bg' => '#e81140',
            'cta_button_enabled' => false,
            'cta_button_text' => 'ফ্রি ক্লাস',
            'cta_button_link' => '/courses?type=free',
            'banner_enabled' => false,
            'banner_mode' => 'image',
            'banner_image_url' => null,
            'banner_link' => '/courses',
            'banner_link_open_new_tab' => false,
            'banner_bg_color' => '#8a0000',
            'banner_text_color' => '#ffffff',
            'banner_title' => 'নতুন ব্যাচে প্রথম ক্লাস একদম ফ্রি!',
            'banner_subtitle' => 'রেজিস্ট্রার করতে এখনই জয়েন করুন',
            'banner_btn_text' => 'ক্লিক করুন',
            'banner_btn_link' => '/courses',
            'banner_btn_bg' => '#16a34a',
            'banner_btn_text_color' => '#ffffff',
            'banner_secondary_text' => 'কল করুন ১৬৯১০',
            'banner_secondary_link' => 'tel:16910',
            'banner_closeable' => true,
            'banner_show_on' => 'all',
            'menu_items' => [
                [
                    'id' => '1',
                    'label' => 'হোম',
                    'label_en' => 'Home',
                    'url' => '/',
                    'is_external' => false,
                    'highlight' => false,
                ],
                [
                    'id' => '2',
                    'label' => 'কোর্সসমূহ',
                    'label_en' => 'Courses',
                    'url' => '/courses',
                    'is_external' => false,
                    'highlight' => false,
                    'children' => [
                        ['id' => '2-1', 'label' => 'সকল কোর্সসমূহ', 'label_en' => 'All Courses', 'url' => '/courses'],
                        ['id' => '2-2', 'label' => 'HSC একাডেমিক সাইকেল', 'label_en' => 'HSC Academic Cycle', 'url' => '/courses'],
                        ['id' => '2-3', 'label' => 'ইঞ্জিনিয়ারিং ও ভার্সিটি ভর্তি', 'label_en' => 'Varsity Admission', 'url' => '/courses'],
                        ['id' => '2-4', 'label' => 'ফ্রি ট্রায়াল ক্লাস', 'label_en' => 'Free Trial Classes', 'url' => '/courses?type=free'],
                    ],
                ],
                [
                    'id' => '3',
                    'label' => 'বইসমূহ ও বান্ডেল',
                    'label_en' => 'Books & Bundles',
                    'url' => '/courses',
                    'is_external' => false,
                    'highlight' => false,
                    'children' => [
                        ['id' => '3-1', 'label' => 'কম্বো কোর্স বান্ডেল', 'label_en' => 'Combo Course Bundles', 'url' => '/courses'],
                        ['id' => '3-2', 'label' => 'লেকচার শিট ও নোটবুক', 'label_en' => 'Lecture Sheets & Notes', 'url' => '/courses'],
                    ],
                ],
                [
                    'id' => '4',
                    'label' => 'ফ্রি রিসোর্স',
                    'label_en' => 'Free Resources',
                    'url' => '/courses?type=free',
                    'is_external' => false,
                    'highlight' => false,
                ],
                [
                    'id' => '5',
                    'label' => 'যোগাযোগ',
                    'label_en' => 'Contact Us',
                    'url' => '/p/contact',
                    'is_external' => false,
                    'highlight' => false,
                ],
                [
                    'id' => '6',
                    'label' => 'ই-বুক ও এক্সাম',
                    'label_en' => 'E-Book & Exams',
                    'url' => '/student/exams',
                    'is_external' => false,
                    'highlight' => true,
                ],
            ],
        ];
    }

    public static function defaultFooterSettings(): array
    {
        return [
            'bg_color' => '#0C0E14',
            'brand_title' => 'EdGenie',
            'brand_subtitle' => '',
            'description' => 'Trade License Number : TRAD/DSCC/022070/2025',
            'badge_text' => 'আমাদের সাথে কানেক্টেড থাকুন',
            'show_badge' => true,
            'column_2_title' => 'তথ্য সমূহ',
            'column_2_links' => [
                ['id' => '1', 'label' => 'Terms and Conditions', 'url' => '/p/terms'],
                ['id' => '2', 'label' => 'Return and Refund Policy', 'url' => '/p/terms'],
                ['id' => '3', 'label' => 'Privacy Policy', 'url' => '/p/privacy-policy'],
                ['id' => '4', 'label' => 'সকল কোর্সসমূহ', 'url' => '/courses'],
            ],
            'column_3_title' => 'প্রোগ্রামসমূহ',
            'column_3_links' => [
                ['id' => '1', 'label' => 'HSC\'25 ব্যাচ', 'url' => '/#hsc25'],
                ['id' => '2', 'label' => 'HSC\'26 ব্যাচ', 'url' => '/#hsc26'],
                ['id' => '3', 'label' => 'HSC\'27 ব্যাচ', 'url' => '/#hsc27'],
                ['id' => '4', 'label' => 'HSC\'28 ব্যাচ', 'url' => '/#hsc28'],
            ],
            'column_4_title' => 'যোগাযোগ',
            'phone' => '01643211561',
            'phone_hours' => '01643211561 (WhatsApp)',
            'email' => 'support@thuhashop.com',
            'address' => '37/2, Pritam Zaman Tower (Level-10), Room No.-1104, Purana Paltan, Kalvert Road, Dhaka-1000',
            'social_links' => [
                ['id' => '1', 'platform' => 'facebook', 'url' => 'https://www.facebook.com/profile.php?id=61558253651874'],
                ['id' => '2', 'platform' => 'youtube', 'url' => 'https://www.youtube.com/@TajwarHasnatThuha'],
                ['id' => '3', 'platform' => 'telegram', 'url' => 'https://t.me/edgenieadmission'],
            ],
            'copyright_text' => 'স্বত্ব © ২০২৬ EdGenie কর্তৃক সর্বস্বত্ব সংরক্ষিত',
            'bottom_credit' => 'EdGenie Online Learning Platform',
        ];
    }

    public static function defaultManualPaymentSettings(): array
    {
        return [
            'bkash' => [
                'enabled' => true,
                'name' => 'bKash',
                'account_number' => '01700000000',
                'type' => 'send_money', // 'send_money' | 'payment' | 'cash_out'
                'instructions' => 'Open your bKash app or dial *247# to Send Money to the recipient number. Enter the TrxID below after payment.',
                'instructions_en' => 'Open your bKash app or dial *247# to Send Money to the recipient number. Enter the TrxID below after payment.',
            ],
            'nagad' => [
                'enabled' => true,
                'name' => 'Nagad',
                'account_number' => '01700000000',
                'type' => 'send_money', // 'send_money' | 'payment' | 'cash_out'
                'instructions' => 'Open your Nagad app or dial *167# to Send Money to the recipient number. Enter the TrxID below after payment.',
                'instructions_en' => 'Open your Nagad app or dial *167# to Send Money to the recipient number. Enter the TrxID below after payment.',
            ],
            'rocket' => [
                'enabled' => true,
                'name' => 'Rocket',
                'account_number' => '01700000000',
                'type' => 'send_money', // 'send_money' | 'payment' | 'cash_out'
                'instructions' => 'Open your Rocket app or dial *322# to Send Money to the recipient number. Enter the TrxID below after payment.',
                'instructions_en' => 'Open your Rocket app or dial *322# to Send Money to the recipient number. Enter the TrxID below after payment.',
            ],
        ];
    }

    public static function defaultShurjopaySettings(): array
    {
        return [
            'enabled' => false,
            'environment' => 'sandbox', // 'sandbox' or 'live'
            'live_api_url' => 'https://engine.shurjopayment.com',
            'live_username' => '',
            'live_password' => '',
            'live_prefix' => 'EDG',
            'sandbox_api_url' => 'https://sandbox.shurjopayment.com',
            'sandbox_username' => 'sp_sandbox',
            'sandbox_password' => '',
            'sandbox_prefix' => 'sp',
            'display_name' => 'Pay with shurjoPay',
            'description' => 'bKash, Nagad, Rocket, Cards',
        ];
    }

    public static function defaultOpenaiSettings(): array
    {
        return [
            'api_key' => '',
            'default_model' => 'gpt-4o-mini',
            'cost_per_1k_input' => 0.00015,
            'cost_per_1k_output' => 0.00060,
        ];
    }

    public static function defaultBkashSettings(): array
    {
        return [
            'enabled' => false,
            'environment' => 'sandbox',
            'live_app_key' => '',
            'live_app_secret' => '',
            'live_username' => '',
            'live_password' => '',
            'sandbox_app_key' => '4f6o0cjiki2rfm34kfdqmuvvbv',
            'sandbox_app_secret' => '2is7hdktrekvrflqvrfu76e9gnmqgnico48b35gah6d0pdap',
            'sandbox_username' => 'sandboxTokenizedUser02',
            'sandbox_password' => 'sandboxTokenizedUser02@12345',
            'merchant_number' => '',
            'display_name' => 'Pay with bKash (বিকাশ)',
            'description' => 'bKash Tokenized Checkout (বিকাশ দিয়ে সাথে সাথে পেমেন্ট করুন)',
        ];
    }

    public static function defaultPlyrSettings(): array
    {
        return [
            'watermark_enabled' => false,
            'watermark_fields' => ['name', 'phone'],
            'watermark_format' => 'name_phone',
            'watermark_opacity' => 35,
            'watermark_speed' => 'normal',
            'watermark_font_size' => 'small',
            'watermark_color' => '#ffffff',
            'watermark_style' => 'text',
        ];
    }

    /**
     * Safe public representation: NEVER exposes payment gateway credentials or OpenAI API keys.
     */
    public function toPublicArray(): array
    {
        $shurjo = is_array($this->shurjopay_settings) ? $this->shurjopay_settings : [];
        $bkash = is_array($this->bkash_settings) ? $this->bkash_settings : [];

        return [
            'id' => $this->id,
            'site_name' => $this->site_name,
            'site_tagline' => $this->site_tagline,
            'default_language' => $this->default_language,
            'logo_url' => $this->logo_url,
            'favicon_url' => $this->favicon_url,
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'primary_color' => $this->primary_color,
            'secondary_color' => $this->secondary_color,
            'copyright_text' => $this->copyright_text,
            'header_settings' => $this->header_settings,
            'footer_settings' => $this->footer_settings,
            'manual_payment_settings' => $this->manual_payment_settings,
            'plyr_settings' => $this->plyr_settings,
            'mobile_app_settings' => $this->mobile_app_settings,
            'shurjopay_settings' => [
                'enabled' => (bool) ($shurjo['enabled'] ?? false),
                'display_name' => $shurjo['display_name'] ?? 'Pay with shurjoPay',
                'description' => $shurjo['description'] ?? 'bKash, Nagad, Rocket, Cards',
            ],
            'bkash_settings' => [
                'enabled' => (bool) ($bkash['enabled'] ?? false),
                'display_name' => $bkash['display_name'] ?? 'Pay with bKash (বিকাশ)',
                'description' => $bkash['description'] ?? 'bKash Tokenized Checkout (বিকাশ দিয়ে সাথে সাথে পেমেন্ট করুন)',
            ],
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (): void {
            \Illuminate\Support\Facades\Cache::forget('website_setting_current_v1');
        });
    }

    public static function current(): self
    {
        return \Illuminate\Support\Facades\Cache::remember('website_setting_current_v1', 300, function () {
            return static::resolveCurrentFromDatabase();
        });
    }

    protected static function resolveCurrentFromDatabase(): self
    {

        $setting = static::first();
        if (! $setting) {
            $setting = static::create([
                'site_name' => 'EdGenie',
                'site_tagline' => 'Premier Online Learning & EdTech Platform',
                'default_language' => 'en',
                'logo_url' => null,
                'favicon_url' => null,
                'contact_email' => 'support@thuhashop.com',
                'contact_phone' => '+880 1700 000000',
                'primary_color' => '#0ea5e9',
                'secondary_color' => '#0f172a',
                'copyright_text' => '© 2026 EdGenie. All rights reserved.',
                'header_settings' => static::defaultHeaderSettings(),
                'footer_settings' => static::defaultFooterSettings(),
                'manual_payment_settings' => static::defaultManualPaymentSettings(),
                'shurjopay_settings' => static::defaultShurjopaySettings(),
                'openai_settings' => static::defaultOpenaiSettings(),
                'plyr_settings' => static::defaultPlyrSettings(),
            ]);
        }

        // Ensure defaults if existing record was created prior to rebrand
        if (in_array($setting->site_name, ['Novonex Academy', 'Monologue Edu'], true)) {
            $header = $setting->header_settings ?? [];
            if (empty($header['brand_title']) || in_array($header['brand_title'], ['Novonex', 'Monologue', 'Monologue Edu'], true)) {
                $header['brand_title'] = 'EdGenie';
                $header['brand_subtitle'] = '';
            }
            $footer = static::defaultFooterSettings();

            $setting->update([
                'site_name' => 'EdGenie',
                'site_tagline' => 'Medical, Varsity & HSC Academic Platform',
                'contact_email' => 'support@thuhashop.com',
                'contact_phone' => '01643211561',
                'primary_color' => '#e81140',
                'secondary_color' => '#0C0E14',
                'copyright_text' => 'স্বত্ব © ২০২৬ EdGenie কর্তৃক সর্বস্বত্ব সংরক্ষিত',
                'header_settings' => $header,
                'footer_settings' => $footer,
            ]);
        }

        if (empty($setting->header_settings)) {
            $setting->header_settings = static::defaultHeaderSettings();
        }
        if (empty($setting->footer_settings)) {
            $setting->footer_settings = static::defaultFooterSettings();
        }
        if (empty($setting->manual_payment_settings)) {
            $setting->manual_payment_settings = static::defaultManualPaymentSettings();
        }
        if (empty($setting->openai_settings)) {
            $setting->openai_settings = static::defaultOpenaiSettings();
        }
        if (empty($setting->shurjopay_settings) || ($setting->shurjopay_settings['live_username'] ?? '') === 'Monologue Edu') {
            $setting->shurjopay_settings = static::defaultShurjopaySettings();
            $setting->saveQuietly();
        }
        if (empty($setting->bkash_settings)) {
            $setting->bkash_settings = static::defaultBkashSettings();
        }
        if (empty($setting->plyr_settings)) {
            $setting->plyr_settings = static::defaultPlyrSettings();
        }

        return $setting;
    }
}
