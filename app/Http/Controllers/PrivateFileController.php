<?php

namespace App\Http\Controllers;

use App\Models\CertificateFile;
use App\Models\ConcernAttachment;
use App\Models\PersonnelDocumentVersion;
use App\Models\PortalItem;
use App\Models\PrivateFile;
use App\Models\RecruitmentApplication;
use App\Models\RecruitmentDocument;
use App\Models\User;
use App\Services\Files\PrivateFileStorage;
use App\Services\Files\PrivateUpload;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PrivateFileController extends Controller
{
    public function avatar(Request $request, User $employee, PrivateFileStorage $storage): Response|StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor->id === $employee->id || $actor->hasAbility('staff.manage') || $actor->hasAbility('pds.read'), 403);
        $file = PrivateFile::where('user_id', $employee->id)->where('purpose', 'profile')->latest('id')->first();
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if (! $request->boolean('fallback') && $file && in_array($file->mime, ['image/jpeg', 'image/png'], true)
            && $storage->exists($file->path)) {
            return $storage->response($file->path, $file->original_name, $headers);
        }
        $initials = htmlspecialchars($employee->initials(), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96" viewBox="0 0 96 96"><rect width="96" height="96" rx="48" fill="#dbeafe"/><text x="48" y="51" text-anchor="middle" dominant-baseline="middle" font-family="-apple-system,Helvetica,Arial,sans-serif" font-size="32" font-weight="600" fill="#1e40af">'.$initials.'</text></svg>';

        return response($svg, 200, $headers + ['Content-Type' => 'image/svg+xml', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'"]);
    }

    public function storeOwnPhoto(Request $request, PrivateUpload $uploads): JsonResponse
    {
        $request->merge(['purpose' => 'profile']);

        return $this->store($request, $request->user(), $uploads);
    }

    public function index(Request $request, User $employee): JsonResponse
    {
        abort_unless($request->user()->id === $employee->id || $request->user()->hasAbility('staff.manage'), 403);

        return response()->json(PrivateFile::where('user_id', $employee->id)->whereIn('purpose', ['personnel', 'profile', 'signature'])
            ->latest('id')->paginate(10, ['id', 'original_name', 'mime', 'size', 'purpose', 'created_at']));
    }

    public function store(Request $request, User $employee, PrivateUpload $uploads): JsonResponse
    {
        $data = $request->validate(['purpose' => ['required', Rule::in(['personnel', 'profile', 'signature', 'certificate', 'government-id', 'portal', 'request-evidence'])],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,gif', 'max:10240']]);
        $actor = $request->user();
        $purpose = $data['purpose'];
        abort_unless(match ($purpose) {
            'portal' => $actor->hasAbility('portal.manage'),
            'profile' => $actor->id === $employee->id || $actor->hasAbility('staff.manage'),
            'personnel', 'signature' => $actor->hasAbility('staff.manage'),
            'request-evidence' => $actor->id === $employee->id || $actor->hasAbility('requests.override'),
            default => ($actor->id === $employee->id && $actor->role !== 'applicant') || $actor->hasAbility('pds.write'),
        }, 403);
        $upload = $request->file('file');
        if (in_array($purpose, ['profile', 'signature'], true)) {
            $request->validate(['file' => ['image', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=4000,max_height=4000']]);
        }
        $record = $uploads->store($upload, $employee, $actor, $purpose);

        return response()->json(['message' => 'File uploaded.', 'id' => $record->id, 'original_name' => $record->original_name], 201);
    }

    public function download(Request $request, PrivateFile $file, PrivateFileStorage $storage): StreamedResponse
    {
        $actor = $request->user();
        $allowed = $actor->id === $file->user_id || $actor->hasAbility('staff.manage');
        if (str_starts_with($file->purpose, 'recruitment-')) {
            $document = RecruitmentDocument::where('private_file_id', $file->id)->first();
            $application = $document?->recruitment_application_id ? RecruitmentApplication::find($document->recruitment_application_id) : null;
            $allowed = $document && ($actor->hasAbility('recruitment.manage')
                || ($document->side === 'requirement' && $actor->id === $document->user_id)
                || ($document->side === 'requirement' && $document->recruitment_application_id === null
                    && RecruitmentApplication::where('user_id', $document->user_id)->whereHas('vacancy.evaluators', fn ($q) => $q->where('users.id', $actor->id))->exists())
                || ($application && $application->vacancy->evaluators()->where('users.id', $actor->id)->exists()));
        } elseif ($file->purpose === 'exam-image') {
            $allowed = false; // Exam snapshots authorize their own image endpoint.
        } elseif ($file->purpose === 'employment-certificate') {
            $allowed = CertificateFile::where('private_file_id', $file->id)->exists()
                && ($actor->id === $file->user_id || $actor->hasAbility('certificates.manage'));
        }
        if (in_array($file->purpose, ['certificate', 'government-id'], true)) {
            $allowed = $allowed || $actor->hasAbility('pds.read');
        } elseif ($file->purpose === 'request-evidence') {
            $ownerDivision = User::whereKey($file->user_id)->value('division_id');
            $divisionReview = $ownerDivision !== null && $actor->actsAsDivisionChiefOf((int) $ownerDivision);
            $allowed = $allowed || $divisionReview || $actor->hasAbility('requests.certify') || $actor->actsAsDirector();
        } elseif ($file->purpose === 'portal') {
            $allowed = $actor->hasAbility('portal.manage') || ($actor->role !== 'applicant' && PortalItem::where('file_id', $file->id)->where('status', 'Active')->exists());
        } elseif ($file->purpose === 'concern') {
            $allowed = $allowed || ($actor->hasAbility('concerns.manage') && ConcernAttachment::where('private_file_id', $file->id)->exists());
        } elseif ($file->purpose === 'personnel-document') {
            $allowed = $allowed || ($actor->hasAbility('documents.manage') && PersonnelDocumentVersion::where('private_file_id', $file->id)->exists());
        }
        abort_unless($allowed, 403);
        if (! $storage->exists($file->path)) {
            Audit::record('file.missing', $file, $actor->id);
            abort(404, 'The file is missing. Please contact HR to repair this attachment.');
        }

        $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if ($request->boolean('preview') && in_array($file->mime, ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return $storage->response($file->path, $file->original_name, $headers);
        }

        return $storage->download($file->path, $file->original_name, $headers);
    }
}
