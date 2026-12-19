<?php

namespace App\Console\Commands;

use App\Models\Page;
use App\Models\WebsiteSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SyncSslcommerzCompliance extends Command
{
    protected $signature = 'compliance:sync-sslcommerz';

    protected $description = 'Sync SSLCommerz required compliance pages, trade license, delivery/refund timelines, and local payment banner.';

    public function handle(): int
    {
        $tradeLicense = 'TRAD/DSCC/022070/2025';
        $registeredAddress = '37/2, Pritam Zaman Tower (Level-10), Room No.-1104, Purana Paltan, Kalvert Road, Dhaka-1000';
        $supportPhone = '01643211561';
        $supportEmail = 'support@thuhashop.com';

        // 1. Return and Refund Policy page
        $refundHtml = <<<HTML
<h1>Return and Refund Policy</h1>
<p><strong>Effective Date:</strong> December 2026</p>
<p>At <strong>EdGenie</strong> (operated under Trade License No: <strong>{$tradeLicense}</strong>), we strive to provide high-quality educational courses, live classes, recorded lectures, study materials, and printed books/resources.</p>

<h2>1. Refund Timeline</h2>
<p>Once a valid refund request is approved, the refund will be processed within <strong>7 to 10 working days</strong> through the original payment method (SSLCommerz / Bank / MFS).</p>

<h2>2. Eligibility for Refund (Digital Courses)</h2>
<ul>
    <li>Refund requests for digital courses must be submitted within 48 hours of enrollment if access issues cannot be resolved by our technical team.</li>
    <li>Duplicate or accidental payments caused by a technical/gateway error are fully refundable after verification.</li>
    <li>Courses where a significant portion of lectures, PDFs, or exams has already been accessed or downloaded may not be eligible for a refund.</li>
</ul>

<h2>3. Return &amp; Replacement (Physical Books / Materials)</h2>
<ul>
    <li>If you receive a damaged, defective, or incorrect book/study material, please contact us within 3 days of delivery with clear photos.</li>
    <li>Approved returns will be replaced or refunded within <strong>7 to 10 working days</strong>.</li>
</ul>

<h2>4. Delivery Timeline</h2>
<ul>
    <li><strong>Digital Courses &amp; Online Access:</strong> Instant activation upon successful payment confirmation.</li>
    <li><strong>Physical Books / Parcels:</strong> Inside Dhaka - <strong>5 days</strong> &amp; Outside Dhaka - <strong>10 days</strong>.</li>
</ul>

<h2>5. Contact for Refunds &amp; Returns</h2>
<p>
    <strong>Phone:</strong> {$supportPhone}<br />
    <strong>Email:</strong> {$supportEmail}<br />
    <strong>Registered Address:</strong> {$registeredAddress}
</p>
HTML;

        Page::updateOrCreate(
            ['slug' => 'refund-policy'],
            [
                'title' => 'Return and Refund Policy',
                'status' => 'published',
                'layout_type' => 'builder',
                'is_system' => true,
                'meta_title' => 'Return and Refund Policy - EdGenie',
                'meta_description' => 'Return and Refund Policy for EdGenie. Approved refunds are processed within 7 to 10 working days.',
                'blocks' => [
                    [
                        'id' => 'refund_policy_rich_text',
                        'type' => 'rich_text',
                        'title' => 'Return and Refund Policy Content',
                        'settings' => [
                            'content' => $refundHtml,
                            'content_en' => $refundHtml,
                        ],
                    ],
                ],
            ]
        );
        $this->info('Synced page: refund-policy');

        // 2. About Us page — keep existing content if present, append compliance details if missing
        $aboutPage = Page::where('slug', 'about-us')->first();
        $aboutComplianceSnippet = <<<HTML
<hr />
<h2>Company &amp; Management Details</h2>
<p><strong>Platform Name:</strong> EdGenie - HSC Academic, Medical and Admission Platform</p>
<p><strong>Business Type:</strong> Online Education, HSC Academic Coaching, Medical &amp; Varsity Admission Preparation, Digital Courses, and Educational Publications.</p>
<p><strong>Trade License Number:</strong> {$tradeLicense}</p>
<p><strong>Registered Address:</strong> {$registeredAddress}</p>
<p><strong>Delivery Time:</strong> Inside Dhaka - 5 days &amp; Outside Dhaka - 10 days (for physical books/materials). Digital courses are activated instantly upon payment confirmation.</p>
<p><strong>Contact Support:</strong> Phone: {$supportPhone} | Email: {$supportEmail}</p>
HTML;

        if ($aboutPage) {
            $blocks = is_array($aboutPage->blocks) ? $aboutPage->blocks : [];
            $serialized = json_encode($blocks);
            if ($serialized === false || !str_contains($serialized, $tradeLicense)) {
                $blocks[] = [
                    'id' => 'about_us_compliance_info',
                    'type' => 'rich_text',
                    'title' => 'Company & Trade License Details',
                    'settings' => [
                        'content' => $aboutComplianceSnippet,
                        'content_en' => $aboutComplianceSnippet,
                    ],
                ];
                $aboutPage->blocks = $blocks;
                $aboutPage->status = 'published';
                $aboutPage->save();
                $this->info('Updated page: about-us (added Trade License & company details)');
            } else {
                $this->info('Page about-us already contains Trade License.');
            }
        } else {
            $aboutDefaultHtml = <<<HTML
<h1>About Us</h1>
<p><strong>EdGenie</strong> is a leading HSC Academic, Medical, and Varsity Admission preparation platform in Bangladesh, dedicated to helping students achieve their academic dreams with expert mentorship, structured live &amp; recorded classes, comprehensive study materials, and smart online exams.</p>
{$aboutComplianceSnippet}
HTML;
            Page::create([
                'slug' => 'about-us',
                'title' => 'About Us',
                'status' => 'published',
                'layout_type' => 'builder',
                'is_system' => true,
                'meta_title' => 'About Us - EdGenie',
                'meta_description' => 'About EdGenie — company details, trade license, registered address, and contact information.',
                'blocks' => [
                    [
                        'id' => 'about_us_rich_text',
                        'type' => 'rich_text',
                        'title' => 'About Us Content',
                        'settings' => [
                            'content' => $aboutDefaultHtml,
                            'content_en' => $aboutDefaultHtml,
                        ],
                    ],
                ],
            ]);
            $this->info('Created page: about-us');
        }

        // 3. Ensure Terms & Conditions mentions delivery, refund timeline, and third-party ad / data responsibility
        $termsPage = Page::where('slug', 'terms')->first();
        if ($termsPage) {
            $blocks = is_array($termsPage->blocks) ? $termsPage->blocks : [];
            $serialized = json_encode($blocks) ?: '';
            $needsUpdate = false;
            $additions = '';

            if (!str_contains($serialized, '7 to 10 working days')) {
                $additions .= '<p><strong>Refund Timeline:</strong> Approved refunds are processed within <strong>7 to 10 working days</strong> via the original payment method.</p>';
            }
            if (!str_contains($serialized, 'Inside Dhaka - 5 days') && !str_contains($serialized, 'Outside Dhaka - 10 days')) {
                $additions .= '<p><strong>Delivery Time:</strong> Inside Dhaka - 5 days &amp; Outside Dhaka - 10 days (for physical products/books). Digital courses are delivered instantly online after payment confirmation.</p>';
            }
            if (!str_contains(strtolower($serialized), 'third-party advertisement') && !str_contains(strtolower($serialized), 'third party')) {
                $additions .= '<p><strong>Third-Party Advertisements &amp; Data Policy:</strong> EdGenie does not allow unauthorized third-party advertisements on this platform. We do not sell or share customer personal information with unauthorized third parties.</p>';
            }
            if (!str_contains($serialized, $tradeLicense)) {
                $additions .= "<p><strong>Trade License Number:</strong> {$tradeLicense} | <strong>Registered Address:</strong> {$registeredAddress}</p>";
            }

            if ($additions !== '') {
                $blocks[] = [
                    'id' => 'terms_sslcommerz_compliance',
                    'type' => 'rich_text',
                    'title' => 'Compliance, Delivery & Data Policy',
                    'settings' => [
                        'content' => '<hr /><h2>Additional Compliance Information</h2>' . $additions,
                        'content_en' => '<hr /><h2>Additional Compliance Information</h2>' . $additions,
                    ],
                ];
                $termsPage->blocks = $blocks;
                $termsPage->status = 'published';
                $termsPage->save();
                $needsUpdate = true;
            }
            $this->info($needsUpdate ? 'Updated page: terms (added compliance addendum)' : 'Page terms already compliant.');
        }

        // 4. Update website_settings.footer_settings
        $setting = WebsiteSetting::first();
        if ($setting) {
            $footer = is_array($setting->footer_settings) ? $setting->footer_settings : [];
            $footer['trade_license'] = $tradeLicense;
            $footer['payment_banner_url'] = '/images/payment-banner.png';
            if (empty($footer['address'])) {
                $footer['address'] = $registeredAddress;
            }

            $footer['column_2_links'] = [
                [
                    'id' => 'footer_about_us',
                    'label' => 'About Us',
                    'label_en' => 'About Us',
                    'url' => '/about-us',
                ],
                [
                    'id' => 'footer_terms',
                    'label' => 'Terms and Conditions',
                    'label_en' => 'Terms and Conditions',
                    'url' => '/terms',
                ],
                [
                    'id' => 'footer_refund',
                    'label' => 'Return and Refund Policy',
                    'label_en' => 'Return and Refund Policy',
                    'url' => '/refund-policy',
                ],
                [
                    'id' => 'footer_privacy',
                    'label' => 'Privacy Policy',
                    'label_en' => 'Privacy Policy',
                    'url' => '/privacy-policy',
                ],
                [
                    'id' => 'footer_courses',
                    'label' => 'সকল কোর্সসমূহ',
                    'label_en' => 'All Courses',
                    'url' => '/courses',
                ],
            ];

            $setting->footer_settings = $footer;
            $setting->save();
            Cache::forget('website_settings_public');
            $this->info('Updated website_settings.footer_settings and cleared cache.');
        } else {
            $this->warn('No WebsiteSetting row found.');
        }

        $this->info('SSLCommerz compliance sync completed successfully.');
        return self::SUCCESS;
    }
}
