<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\Semester;
use App\Models\SchoolClass;
use App\Models\Course;
use App\Models\Exam;
use App\Models\StudentExam;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

class StudentController extends Controller
{

    /*
    |------------------------------------------------------------------
    | 🎓 Dashboard ذكي + AI
    |------------------------------------------------------------------
    */
    public function dashboard()
    {
        $student = Student::where('user_id', auth()->id())->first();

        if (!$student) {
            abort(404, 'لا يوجد طالب مرتبط بهذا الحساب');
        }

        // 🧠 بيانات التحليل
        $response_time = $student->response_time ?? 2;
        $accuracy = $student->accuracy ?? 70;
        $error_rate = $student->error_rate ?? 30;

        // 🧠 تشغيل AI
        [$level, $type] = $this->runAI($response_time, $accuracy, $error_rate);

        // تحديث البيانات
        $student->update([
            'learning_level' => $level,
            'disability_type' => $type
        ]);

        /*
        |--------------------------------------------------------------
        | 🎯 توصية الكورسات
        |--------------------------------------------------------------
        */
        $courses = Course::where('class_id', $student->class_id)->get();

        if ($courses->isNotEmpty()) {

            if ($level == 'low') {
                $courses = $courses->sortBy('created_at');
            } elseif ($level == 'medium') {
                $courses = $courses->shuffle();
            } elseif ($level == 'high') {
                $courses = $courses->sortByDesc('created_at');
            }

            $courses = $courses->take(6);
        }

        if ($courses->isEmpty()) {
            $courses = Course::latest()->take(6)->get();
        }

        /*
        |--------------------------------------------------------------
        | 📊 إحصائيات
        |--------------------------------------------------------------
        */
        $examsCount = Exam::where('class_id', $student->class_id)->count();
        $resultsCount = StudentExam::where('student_id', $student->id)->count();

        return view('student.dashboard', compact(
            'student',
            'level',
            'type',
            'courses',
            'examsCount',
            'resultsCount'
        ));
    }

    /*
    |------------------------------------------------------------------
    | 🧠 دالة AI (مهمة جداً)
    |------------------------------------------------------------------
    */
    private function runAI($response_time, $accuracy, $error_rate)
    {
        $path = base_path('ai/predict.py');
        $python = "\"C:\\Users\\MSI-15\\AppData\\Local\\Programs\\Python\\Python311\\python.exe\"";

        $command = "$python \"$path\" $response_time $accuracy $error_rate";
        $output = shell_exec($command . " 2>&1");

        $level = 'medium';
        $type = 'learning';

        if ($output) {
            $lines = explode("\n", $output);
            $lastLine = trim(end($lines));

            if (str_contains($lastLine, ',')) {
                $result = explode(",", $lastLine);

                if (count($result) == 2) {
                    $level = strtolower(trim($result[0]));
                    $type = strtolower(trim($result[1]));
                }
            }
        }

        return [$level, $type];
    }

    /*
    |------------------------------------------------------------------
    | عرض الطلاب
    |------------------------------------------------------------------
    */
    public function index(Request $request)
    {
        $students = Student::when($request->search, function ($query) use ($request) {
            return $query->where('name', 'like', '%' . $request->search . '%')
                ->orWhere('national_id', 'like', '%' . $request->search . '%');
        })->paginate(10);

        $classes = SchoolClass::all();
        $semesters = Semester::all();

        return view('students.index', compact('students', 'classes', 'semesters'));
    }

    /*
    |------------------------------------------------------------------
    | إنشاء طالب
    |------------------------------------------------------------------
    */
    public function create()
    {
        $semesters = Semester::all();
        $classes = SchoolClass::all();

        return view('students.create', compact('semesters', 'classes'));
    }

    /*
    |------------------------------------------------------------------
    | تخزين طالب + AI 🔥
    |------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required',
            'national_id' => 'required|unique:students,national_id',
            'gender' => 'required',
            'birth_date' => 'required|date',
            'semester_id' => 'required|exists:semesters,id',
            'class_id' => 'required|exists:classes,id',
        ]);

        DB::beginTransaction();

        try {

            // 🧠 بيانات أولية
            $response_time = 2;
            $accuracy = 70;
            $error_rate = 30;

            [$level, $disability] = $this->runAI($response_time, $accuracy, $error_rate);

            // 🔥 توليد الإيميل
            $email = $request->national_id . '@school.com';

            // 🔥 إنشاء أو تحديث المستخدم
            $user = User::updateOrCreate(
                ['email' => $email],
                [
                    'name' => $request->name,
                    'password' => Hash::make($request->national_id),
                    'role' => 'student',
                    'must_change_password' => 1
                ]
            );

            // 💾 إنشاء الطالب
            $student = new Student();

            $student->name = $request->name;
            $student->national_id = $request->national_id;
            $student->gender = $request->gender;
            $student->birth_date = $request->birth_date;
            $student->semester_id = $request->semester_id;
            $student->class_id = $request->class_id;

            // 🧠 AI
            $student->learning_level = $level;
            $student->disability_type = $disability;

            // 📊 تحليل
            $student->response_time = $response_time;
            $student->accuracy = $accuracy;
            $student->error_rate = $error_rate;

            // ✅ الحقول الإضافية
            $student->entry_date = now();
            $student->academic_year = now()->year;
            $student->status = 'مواطن';

            // 🔥 الربط مع user
            $student->user_id = $user->id;

            $student->save();

            DB::commit();

            return redirect()->route('students.index')
                ->with('success', 'تم إضافة الطالب + إنشاء حسابه تلقائياً 🔥');

        } catch (\Exception $e) {

            DB::rollBack();

            return back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    /*
    |------------------------------------------------------------------
    | عرض طالب
    |------------------------------------------------------------------
    */
    public function show(Student $student)
    {
        return view('students.show', compact('student'));
    }

    /*
    |------------------------------------------------------------------
    | تعديل طالب
    |------------------------------------------------------------------
    */
    public function edit(Student $student)
    {
        $semesters = Semester::all();
        $classes = SchoolClass::all();

        return view('students.edit', compact('student', 'semesters', 'classes'));
    }

    /*
    |------------------------------------------------------------------
    | تحديث طالب
    |------------------------------------------------------------------
    */
    public function update(Request $request, Student $student)
    {
        $request->validate([
            'name' => 'required',
            'national_id' => 'required|unique:students,national_id,' . $student->id,
            'gender' => 'required',
            'birth_date' => 'required|date',
            'semester_id' => 'required|exists:semesters,id',
            'class_id' => 'required|exists:classes,id',
        ]);

        $student->update($request->all());

        return redirect()->route('students.index')
            ->with('success', 'تم تعديل بيانات الطالب');
    }

    /*
    |------------------------------------------------------------------
    | حذف طالب
    |------------------------------------------------------------------
    */
    public function destroy(Student $student)
    {
        $student->delete();

        return redirect()->route('students.index')
            ->with('success', 'تم حذف الطالب');
    }
}