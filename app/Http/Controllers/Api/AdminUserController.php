<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\TeacherProfile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query();

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $digits = preg_replace('/\D+/', '', $search);
            $query->where(function ($q) use ($search, $digits) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('guardian_phone', 'like', "%{$search}%")
                  ->orWhere('registration_number', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");

                if (! empty($digits)) {
                    $q->orWhere('phone', 'like', "%{$digits}%")
                      ->orWhere('guardian_phone', 'like', "%{$digits}%");
                }
            });
        }

        $users = $query->with(['teacherProfile', 'customRole'])
            ->withCount(['enrollments', 'instructedCourses'])
            ->latest()
            ->paginate($request->integer('per_page', 15));

        return response()->json($users);
    }

    public function show(User $user): JsonResponse
    {
        return response()->json([
            'user' => $user->load([
                'enrolledCourses' => function ($query) {
                    $query->select('courses.id', 'courses.title', 'courses.slug', 'courses.price', 'courses.sale_price', 'courses.thumbnail', 'courses.status')
                          ->withPivot(['id', 'status', 'enrolled_at', 'expires_at'])
                          ->latest('enrollments.created_at');
                },
                'instructedCourses' => function ($query) {
                    $query->select('courses.id', 'courses.title', 'courses.slug', 'courses.price', 'courses.status', 'courses.thumbnail');
                },
                'orders' => function ($query) {
                    $query->select('id', 'user_id', 'course_id', 'order_number', 'final_amount', 'payment_status', 'order_status', 'payment_method', 'created_at')
                          ->with('course:id,title,thumbnail')
                          ->latest();
                },
                'examSubmissions' => function ($query) {
                    $query->select('id', 'exam_id', 'user_id', 'total_marks', 'obtained_marks', 'total_questions', 'total_answered', 'total_correct', 'total_wrong', 'status', 'submitted_at')
                          ->with('exam:id,title')
                          ->latest();
                },
                'affiliateProfile',
                'teacherProfile',
            ])->loadCount(['enrollments', 'orders', 'examSubmissions', 'instructedCourses']),
        ]);
    }

    public function changeRole(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'string'],
            'custom_role_id' => ['nullable'],
        ]);

        $newRole = $validated['role'];
        $oldRole = $user->role;
        $customRoleId = $request->input('custom_role_id');

        // If custom role is selected
        if ($newRole === 'custom' || (! empty($customRoleId) && $newRole !== 'admin' && $newRole !== 'teacher' && $newRole !== 'student')) {
            $user->update([
                'role' => 'custom',
                'custom_role_id' => $customRoleId,
            ]);
            $roleObj = \App\Models\Role::find($customRoleId);
            $roleTitle = $roleObj ? $roleObj->name : 'কাস্টম রোল';
            AuditLog::log('user_role_changed', 'User', $user->id, ['role' => $oldRole], ['role' => 'custom', 'custom_role_id' => $customRoleId]);
            return response()->json([
                'message' => "ইউজারের রোল সফলভাবে '{$roleTitle}' এ পরিবর্তন করা হয়েছে।",
                'user' => $user->fresh(['teacherProfile', 'customRole']),
            ]);
        }

        if ($oldRole === $newRole && ! $customRoleId) {
            return response()->json(['message' => 'রোল অপরিবর্তিত রয়েছে।']);
        }

        // Prevent demoting the last active admin
        if ($oldRole === User::ROLE_ADMIN && $newRole !== User::ROLE_ADMIN) {
            $activeAdminCount = User::where('role', User::ROLE_ADMIN)
                ->where('status', User::STATUS_ACTIVE)
                ->where('id', '!=', $user->id)
                ->count();

            if ($activeAdminCount === 0) {
                return response()->json([
                    'message' => 'সিস্টেমে অন্তত একজন সক্রিয় অ্যাডমিন থাকা আবশ্যক। এই অ্যাডমিনকে ডিমোট করা যাবে না।',
                ], 422);
            }
        }

        $user->update([
            'role' => $newRole,
            'custom_role_id' => null,
        ]);

        if ($newRole === User::ROLE_TEACHER) {
            TeacherProfile::firstOrCreate(['user_id' => $user->id]);
        }

        AuditLog::log('user_role_changed', 'User', $user->id, ['role' => $oldRole], ['role' => $newRole]);

        return response()->json([
            'message' => "ইউজারের রোল সফলভাবে {$newRole} এ পরিবর্তন করা হয়েছে।",
            'user' => $user->fresh(['teacherProfile', 'customRole']),
        ]);
    }

    public function toggleStatus(User $user): JsonResponse
    {
        $newStatus = $user->status === User::STATUS_ACTIVE ? User::STATUS_INACTIVE : User::STATUS_ACTIVE;

        // Prevent deactivating the last active admin
        if ($user->isAdmin() && $newStatus === User::STATUS_INACTIVE) {
            $otherActiveAdmins = User::where('role', User::ROLE_ADMIN)
                ->where('status', User::STATUS_ACTIVE)
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                return response()->json([
                    'message' => 'একমাত্র সক্রিয় অ্যাডমিন অ্যাকাউন্টটি নিষ্ক্রিয় করা যাবে না।',
                ], 422);
            }
        }

        $oldStatus = $user->status;
        $user->update(['status' => $newStatus]);

        AuditLog::log('user_status_changed', 'User', $user->id, ['status' => $oldStatus], ['status' => $newStatus]);

        return response()->json([
            'message' => 'ইউজার স্ট্যাটাস পরিবর্তন করা হয়েছে।',
            'user' => $user->fresh(),
        ]);
    }

    /**
     * Create a new user (Student, Teacher, or Admin)
     */
    public function store(Request $request): JsonResponse
    {
        $normalizedPhone = User::normalizePhone($request->input('phone'));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'role' => ['required', 'string'],
            'custom_role_id' => ['nullable'],
            'status' => ['nullable', 'in:active,inactive'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_address' => ['nullable', 'string', 'max:500'],
            't_shirt_size' => ['nullable', 'string', 'in:S,M,L,XL,XXL,3XL'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
        ], [
            'name.required' => 'ব্যবহারকারীর পুরো নাম আবশ্যক।',
            'phone.required' => 'মোবাইল নম্বর আবশ্যক।',
            'email.required' => 'ইমেইল এড্রেস আবশ্যক।',
            'email.unique' => 'এই ইমেইলটি ইতিমধ্যে ব্যবহৃত হয়েছে।',
            'password.required' => 'পাসওয়ার্ড প্রদান করুন।',
            'password.min' => 'পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে।',
            'role.required' => 'ব্যবহারকারীর রোল নির্বাচন করুন।',
        ]);

        if (! $normalizedPhone || ! User::isValidPhoneNumber($normalizedPhone)) {
            return response()->json([
                'message' => 'অনুগ্রহ করে সঠিক ১১ ডিজিটের বাংলাদেশি মোবাইল নম্বর দিন।',
                'errors' => ['phone' => ['সঠিক বাংলাদেশি মোবাইল নম্বর প্রদান করুন।']],
            ], 422);
        }

        if (User::where('phone', $normalizedPhone)->exists()) {
            return response()->json([
                'message' => 'এই মোবাইল নম্বরটি দিয়ে ইতিমধ্যে একটি অ্যাকাউন্ট রয়েছে।',
                'errors' => ['phone' => ['এই মোবাইল নম্বরটি ইতিমধ্যে ব্যবহৃত হয়েছে।']],
            ], 422);
        }

        $user = User::create([
            'name' => trim($validated['name']),
            'phone' => $normalizedPhone,
            'guardian_phone' => User::normalizeGuardianPhone($validated['guardian_phone'] ?? null),
            'guardian_address' => filled($validated['guardian_address'] ?? null) ? trim((string) $validated['guardian_address']) : null,
            't_shirt_size' => filled($validated['t_shirt_size'] ?? null) ? $validated['t_shirt_size'] : null,
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'email' => strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'],
            'custom_role_id' => $validated['custom_role_id'] ?? null,
            'status' => $validated['status'] ?? User::STATUS_ACTIVE,
        ]);

        if ($user->role === User::ROLE_TEACHER) {
            TeacherProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'designation' => $request->input('designation') ?: 'শিক্ষক (Instructor)',
                    'institution' => $request->input('institution') ?: 'EdGenie ফ্যাকাল্টি',
                    'photo_url' => $request->input('photo_url'),
                    'bio' => $request->input('bio'),
                    'is_featured' => true,
                ]
            );
        }

        AuditLog::log('user_created_by_admin', 'User', $user->id, null, [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
        ]);

        return response()->json([
            'message' => 'নতুন ব্যবহারকারী সফলভাবে তৈরি করা হয়েছে।',
            'user' => $user->load(['teacherProfile'])->loadCount(['enrollments', 'instructedCourses']),
        ], 201);
    }

    /**
     * Admin update user profile details (including guardian phone, address, t-shirt size, DOB)
     */
    public function update(Request $request, User $user): JsonResponse
    {
        User::ensureProfileColumnsExist();

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_address' => ['nullable', 'string', 'max:500'],
            't_shirt_size' => ['nullable', 'string', 'in:S,M,L,XL,XXL,3XL'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
        ], [
            't_shirt_size.in' => 'অনুগ্রহ করে সঠিক টি-শার্ট সাইজ নির্বাচন করুন।',
            'date_of_birth.before' => 'জন্ম তারিখ আজকের তারিখের আগে হতে হবে।',
        ]);

        $rawGuardianPhone = $request->input('guardian_phone');
        $normalizedGuardianPhone = null;
        if (! blank($rawGuardianPhone)) {
            if (! preg_match('/^\+?[0-9\s\-()]{8,20}$/', trim((string) $rawGuardianPhone))) {
                return response()->json([
                    'message' => 'অনুগ্রহ করে অভিভাবকের সঠিক ফোন নম্বর দিন।',
                    'errors' => ['guardian_phone' => ['অভিভাবকের সঠিক ফোন নম্বর দিন।']],
                ], 422);
            }
            $normalizedGuardianPhone = User::normalizeGuardianPhone((string) $rawGuardianPhone);
        }

        $oldValues = [
            'name' => $user->name,
            'email' => $user->email,
            'guardian_phone' => $user->guardian_phone,
            'guardian_address' => $user->guardian_address,
            't_shirt_size' => $user->t_shirt_size,
            'date_of_birth' => $user->date_of_birth ? $user->date_of_birth->format('Y-m-d') : null,
        ];

        $updates = [];
        if (array_key_exists('name', $validated)) {
            $updates['name'] = trim($validated['name']);
        }
        if (array_key_exists('email', $validated)) {
            $updates['email'] = strtolower(trim($validated['email']));
        }
        if ($request->exists('guardian_phone')) {
            $updates['guardian_phone'] = $normalizedGuardianPhone;
        }
        if ($request->exists('guardian_address')) {
            $updates['guardian_address'] = filled($validated['guardian_address'] ?? null)
                ? trim((string) $validated['guardian_address'])
                : null;
        }
        if ($request->exists('t_shirt_size')) {
            $updates['t_shirt_size'] = filled($validated['t_shirt_size'] ?? null)
                ? $validated['t_shirt_size']
                : null;
        }
        if ($request->exists('date_of_birth')) {
            $updates['date_of_birth'] = $validated['date_of_birth'] ?: null;
        }

        $user->update($updates);

        AuditLog::log('user_profile_updated_by_admin', 'User', $user->id, $oldValues, $updates);

        return response()->json([
            'message' => 'শিক্ষার্থীর প্রোফাইল তথ্য সফলভাবে আপডেট করা হয়েছে।',
            'user' => $user->fresh(['teacherProfile', 'customRole'])->loadCount(['enrollments', 'instructedCourses']),
        ]);
    }

    /**
     * Delete user account
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        // Prevent deleting self
        if ($request->user() && $request->user()->id === $user->id) {
            return response()->json([
                'message' => 'আপনি নিজের অ্যাডমিন অ্যাকাউন্ট নিজে ডিলিট করতে পারবেন না।',
            ], 422);
        }

        // Prevent deleting the last active admin
        if ($user->isAdmin()) {
            $otherActiveAdmins = User::where('role', User::ROLE_ADMIN)
                ->where('status', User::STATUS_ACTIVE)
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                return response()->json([
                    'message' => 'সিস্টেমে অন্তত একজন সক্রিয় অ্যাডমিন থাকা আবশ্যক। এই অ্যাডমিন অ্যাকাউন্ট ডিলিট করা যাবে না।',
                ], 422);
            }
        }

        $userId = $user->id;
        $userName = $user->name;
        $userRole = $user->role;

        DB::transaction(function () use ($user) {
            // Nullify legacy instructor foreign key if present
            Course::where('instructor_id', $user->id)->update(['instructor_id' => null]);

            // Detach course instructors many-to-many
            $user->instructedCourses()->detach();

            // Revoke tokens
            $user->tokens()->delete();

            // Delete the user record
            $user->delete();
        });

        AuditLog::log('user_deleted_by_admin', 'User', $userId, [
            'name' => $userName,
            'role' => $userRole,
        ], null);

        return response()->json([
            'message' => 'ব্যবহারকারী অ্যাকাউন্ট সফলভাবে ডিলিট করা হয়েছে।',
        ]);
    }

    /**
     * Update teacher profile details
     */
    public function updateTeacherProfile(Request $request, User $user): JsonResponse
    {
        if ($user->role !== User::ROLE_TEACHER) {
            return response()->json(['message' => 'এই ব্যবহারকারী একজন শিক্ষক নন।'], 422);
        }

        $validated = $request->validate([
            'designation' => ['nullable', 'string', 'max:255'],
            'institution' => ['nullable', 'string', 'max:255'],
            'photo_url' => ['nullable', 'string'],
            'bio' => ['nullable', 'string'],
            'expertise' => ['nullable', 'string', 'max:255'],
            'is_featured' => ['nullable', 'boolean'],
        ]);

        $profile = TeacherProfile::updateOrCreate(
            ['user_id' => $user->id],
            $validated
        );

        return response()->json([
            'message' => 'শিক্ষকের প্রোফাইল তথ্য সফলভাবে সংরক্ষিত হয়েছে।',
            'profile' => $profile,
            'user' => $user->load('teacherProfile'),
        ]);
    }
}
