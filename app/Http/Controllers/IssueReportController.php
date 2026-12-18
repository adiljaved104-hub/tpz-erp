<?php

namespace App\Http\Controllers;

use App\Filament\Pages\IssueCenter;
use App\Models\IssueAttachment;
use App\Models\IssueReport;
use App\Services\Issues\IssueManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class IssueReportController extends Controller
{
    public function __construct(private readonly IssueManagement $issues) {}

    public function index(Request $request)
    {
        return redirect()->to(IssueCenter::getUrl($request->only('status', 'category')));
    }

    public function create()
    {
        return redirect()->to(IssueCenter::getUrl(['new' => 1]));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(['inventory', 'sales', 'purchasing', 'finance', 'access', 'performance', 'other'])],
            'severity' => ['nullable', Rule::in(['low', 'medium', 'high', 'critical'])],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'screenshot' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
        ]);
        $report = $this->issues->submit($request->user(), $data, $request);

        return redirect()->to(IssueCenter::getUrl(['issue' => $report->id]))->with('status', 'Issue reported. Reference: '.$report->reference);
    }

    public function show(Request $request, IssueReport $issue)
    {
        abort_unless($this->issues->view($request->user(), $issue), 403);

        return redirect()->to(IssueCenter::getUrl(['issue' => $issue->id]));
    }

    public function comment(Request $request, IssueReport $issue): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']]);
        $this->issues->comment($request->user(), $issue, $data['body']);

        return back()->with('status', 'Comment added.');
    }

    public function update(Request $request, IssueReport $issue): RedirectResponse
    {
        abort_unless($this->issues->owner($request->user()), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['open', 'investigating', 'resolved', 'reopened', 'confirmed'])],
            'priority' => ['required', Rule::in(['low', 'normal', 'high', 'critical'])],
            'assigned_user_id' => ['nullable', 'integer', Rule::exists('employees', 'user_id')->where('status', true)],
            'resolution' => ['nullable', 'string', 'max:5000'],
        ]);
        $this->issues->update($request->user(), $issue, $data);

        return back()->with('status', 'Issue updated.');
    }

    public function confirm(Request $request, IssueReport $issue): RedirectResponse
    {
        $data = $request->validate(['fixed' => ['required', 'boolean']]);
        $this->issues->confirm($request->user(), $issue, (bool) $data['fixed']);

        return back()->with('status', 'Response recorded.');
    }

    public function attachment(Request $request, IssueAttachment $attachment): BinaryFileResponse
    {
        abort_unless($this->issues->view($request->user(), $attachment->issueReport), 403);
        abort_unless(Storage::disk('local')->exists($attachment->path), 404);

        return response()->file(Storage::disk('local')->path($attachment->path), [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => 'inline; filename="issue-screenshot"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
