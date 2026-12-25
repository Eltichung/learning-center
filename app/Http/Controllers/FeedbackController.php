<?php

namespace App\Http\Controllers;

use App\Models\Feedback;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Góp ý của giáo viên gửi đội ngũ quản trị.
 * Route chỉ cần 'auth' (không 'active.sub') để GV hết hạn gói vẫn góp ý được.
 */
class FeedbackController extends Controller
{
    public function create(Request $request)
    {
        $mine = Feedback::where('user_id', $request->user()->id)->latest('id')->limit(20)->get();

        return ($request->boolean('partial') || $request->ajax())
            ? view('feedback.partials.mine', compact('mine'))
            : view('feedback.create', compact('mine'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(Feedback::CATEGORIES))],
            'content'  => ['required', 'string', 'min:5', 'max:2000'],
        ], [
            'content.required' => 'Vui lòng nhập nội dung góp ý.',
            'content.min'      => 'Nội dung góp ý quá ngắn (tối thiểu 5 ký tự).',
            'content.max'      => 'Nội dung góp ý tối đa 2000 ký tự.',
        ]);

        $u = $request->user();
        $fb = Feedback::create([
            'user_id'  => $u->id,
            'name'     => $u->name,
            'email'    => $u->email,
            'phone'    => $u->phone,
            'category' => $data['category'],
            'content'  => $data['content'],
            'status'   => 'new',
        ]);

        app(\App\Services\TelegramNotifier::class)->feedback($fb);

        return $this->respondOk($request, 'Cảm ơn bạn đã góp ý! Đội ngũ sẽ xem và phản hồi sớm.');
    }
}
