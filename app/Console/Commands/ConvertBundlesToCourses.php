<?php

namespace App\Console\Commands;

use App\Services\BundleToCourseConverter;
use Illuminate\Console\Command;

class ConvertBundlesToCourses extends Command
{
    protected $signature = 'bundles:convert-to-courses';

    protected $description = 'Convert all course bundles into standalone courses while linking all child sections, lessons, materials, exams, and preserving enrollments.';

    public function handle(BundleToCourseConverter $converter): int
    {
        $results = $converter->convertAll();

        if (empty($results)) {
            $this->info('No bundles found to convert.');
            return self::SUCCESS;
        }

        $this->table(
            ['Bundle ID', 'Bundle Title', 'Course ID', 'Course Slug', 'Mode', 'Sections+', 'Exams+', 'Enrollments+'],
            array_map(fn (array $r) => [
                $r['bundle_id'],
                $r['bundle_title'],
                $r['course_id'],
                $r['course_slug'],
                $r['created_new_course'] ? 'created' : 'reused',
                $r['sections_linked'],
                $r['exams_linked'],
                $r['enrollments_synced'],
            ], $results)
        );

        $this->info('Converted ' . count($results) . ' bundle(s) successfully.');

        return self::SUCCESS;
    }
}
