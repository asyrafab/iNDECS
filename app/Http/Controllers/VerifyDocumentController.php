<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Signing\VerificationCode;
use App\Services\Signing\VerificationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** KEJ-001: public verification by code. No login; anyone holding the code may check. */
final class VerifyDocumentController extends Controller
{
    public function __construct(private readonly VerificationPresenter $presenter) {}

    public function index(): View
    {
        return view('public.verify.index');
    }

    public function lookup(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:40']], [], ['code' => 'kod pengesahan']);
        $code = VerificationCode::normalise((string) $request->input('code'));
        if (strlen($code) !== 12) {
            return back()->withErrors(['code' => 'Kod pengesahan mengandungi 12 aksara, contohnya ABCD-EFGH-JKMN.'])->withInput();
        }

        return redirect()->route('verify.show', $code);
    }

    public function show(string $code): View|RedirectResponse|Response
    {
        $normal = VerificationCode::normalise($code);
        if ($normal !== $code && strlen($normal) === 12) {
            return redirect()->route('verify.show', $normal);
        }
        $record = $this->presenter->for($normal);
        if ($record === null) {
            return response()->view('public.verify.not-found', ['code' => $code], 404)->header('Cache-Control', 'no-store');
        }

        return view('public.verify.show', ['record' => $record]);
    }

    public function hash(Request $request, string $code): JsonResponse
    {
        $document = $this->presenter->document($code);
        abort_if($document === null, 404);
        $sha256 = $request->input('sha256');
        if (! is_string($sha256) || preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            return response()->json(['message' => 'Cap jari fail tidak sah.'], 422);
        }

        return response()->json(['result' => $this->presenter->check($document, $sha256)]);
    }
}
