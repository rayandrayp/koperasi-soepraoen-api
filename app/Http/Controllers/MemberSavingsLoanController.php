<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\SavingsLoan\ListLoansRequest;
use App\Http\Requests\SavingsLoan\ListSavingsTransactionsRequest;
use App\Http\Requests\SavingsLoan\StoreLoanRequest;
use App\Http\Resources\LoanResource;
use App\Http\Resources\SavingsAccountResource;
use App\Http\Resources\SavingsTransactionResource;
use App\Http\Support\ListQuery;
use App\Models\Loan;
use App\Models\Member;
use App\Models\User;
use App\Services\LoanService;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Simpan pinjam milik anggota yang sedang masuk (aplikasi anggota).
 */
class MemberSavingsLoanController extends Controller
{
    public function __construct(private readonly LoanService $loans) {}

    /**
     * Simpanan saya
     *
     * Saldo per jenis, total, plafon pinjaman, dan kelayakan mengajukan pinjaman baru.
     */
    public function savings(Request $request): SavingsAccountResource
    {
        $member = $this->member($request);
        $account = $member->savingsAccount->setRelation('member', $member);

        return (new SavingsAccountResource($account))->withEligibility($this->loans->eligibility($member, $account));
    }

    /**
     * Riwayat simpanan saya
     */
    public function savingsTransactions(ListSavingsTransactionsRequest $request): AnonymousResourceCollection
    {
        $account = $this->member($request)->savingsAccount;

        return SavingsTransactionResource::collection(SavingsController::transactionQuery($account, $request)->paginate(ListQuery::perPage($request)));
    }

    /**
     * Pinjaman saya
     */
    public function loans(ListLoansRequest $request): AnonymousResourceCollection
    {
        $member = $this->member($request);
        $query = Loan::query()->with(['member', 'installments', 'decider'])->where('member_id', $member->id)
            ->when($request->statuses() !== [], fn ($q) => $q->whereIn('status', $request->statuses()));

        return LoanResource::collection(ListQuery::sort($query, $request, '-submitted_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Detail pinjaman saya
     *
     * Termasuk jadwal angsuran dan riwayat pembayaran.
     */
    public function loan(Request $request, Loan $loan): LoanResource
    {
        abort_unless($loan->member_id === $this->member($request)->id, 404);

        return new LoanResource($loan->load(['member', 'installments', 'payments', 'decider']));
    }

    /**
     * Ajukan pinjaman
     *
     * Wajib header `Idempotency-Key`; pengulangan mengembalikan pengajuan yang sama (200).
     * Simpanan bukan syarat mengajukan (AR-18); plafon anggota baru = `plafon_base` di `GET /loan-rules`.
     * Error: `LOAN_NOT_ELIGIBLE` (422; anggota nonaktif atau masih ada pengajuan/pinjaman berjalan),
     * `VALIDATION_FAILED` (nominal di luar minimum–plafon, tenor tidak tersedia), `IDEMPOTENCY_KEY_REUSED`.
     */
    #[IdempotencyKeyHeader]
    #[Response(201, 'Pengajuan pinjaman baru dicatat.', type: 'array{data: LoanResource}')]
    #[Response(200, 'Pengulangan: pengajuan pinjaman yang sudah dicatat dengan key ini.', type: 'array{data: LoanResource}')]
    #[IdempotentReplayedHeader(201)]
    #[IdempotentReplayedHeader(200)]
    public function apply(StoreLoanRequest $request): JsonResponse
    {
        [$loan, $replayed] = $this->loans->apply(
            $this->member($request),
            $request->integer('amount'),
            $request->integer('tenor'),
            $request->string('purpose')->trim()->value(),
            $request->idempotencyKey(),
        );

        return (new LoanResource($loan->load(['member', 'installments', 'decider'])))
            ->response()
            ->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    private function member(Request $request): Member
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasRole(Role::Anggota->value) && $user->member !== null, 403);

        return $user->member;
    }
}
