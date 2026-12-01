<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicantDraft;
use App\Models\Company;
use App\Models\DraftParty;
use App\Models\User;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use Tests\Feature\Kejuruteraan\BuildsIssuableLjup;

/**
 * PRC-001 Part 2 fixture: PSP "Perunding" registers an LJUP draft (created by its handler) and developer "Pemaju"
 * is the other party. Call setUpTwoCompanies() after setUpLjupOfficerWorld().
 */
trait BuildsTwoCompanyDraft
{
    use BuildsIssuableLjup;

    protected Company $psp;

    protected Company $dev;

    protected User $pspAdmin;

    protected User $pspHandler;

    protected User $pspMember;

    protected User $devAdmin;

    protected User $devHandler;

    protected User $devMember;

    protected ApplicantDraft $draft;

    protected function setUpTwoCompanies(string $registering = 'psp'): void
    {
        $companies = app(CompanyService::class);
        $this->pspAdmin = $this->applicant('admin@psp.test', name: 'Admin Perunding');
        $this->psp = $companies->register($this->pspAdmin, 'Perunding', '202001012345');
        $this->pspHandler = $this->memberOf('202001012345', $this->pspAdmin, 'handler@psp.test', 'Pengendali Perunding');
        $this->pspMember = $this->memberOf('202001012345', $this->pspAdmin, 'member@psp.test', 'Ahli Perunding');
        $this->devAdmin = $this->applicant('admin@pemaju.test', name: 'Admin Pemaju');
        $this->dev = $companies->register($this->devAdmin, 'Pemaju', '202001054321');
        $this->devHandler = $this->memberOf('202001054321', $this->devAdmin, 'handler@pemaju.test', 'Pengendali Pemaju');
        $this->devMember = $this->memberOf('202001054321', $this->devAdmin, 'member@pemaju.test', 'Ahli Pemaju');

        $creator = $registering === 'psp' ? $this->pspHandler : $this->devHandler;
        $this->draft = $this->ljupDraft($creator);
        app(DraftAccess::class)->attachNewDraft($creator, $this->draft, $registering); // the role on this draft
        $this->draft->refresh();
    }

    protected function memberOf(string $ssm, User $admin, string $email, string $name): User
    {
        $user = $this->applicant($email, name: $name);
        $companies = app(CompanyService::class);
        $companies->approve($admin, $companies->requestJoin($user, $ssm)->id);

        return $user;
    }

    /** Inserts the other party directly (the service is tested on its own) and lets its admin assign its handler. */
    protected function assignOtherParty(string $status = 'active'): DraftParty
    {
        $registeringIsPsp = $this->draft->company_id === $this->psp->id;
        $other = $registeringIsPsp ? $this->dev : $this->psp;
        $party = new DraftParty;
        $party->forceFill(['draft_id' => $this->draft->id, 'company_id' => $other->id, 'status' => $status,
            'invited_by' => $registeringIsPsp ? $this->pspAdmin->id : $this->devAdmin->id])->save();
        if ($status === 'active') {
            [$admin, $handler] = $registeringIsPsp ? [$this->devAdmin, $this->devHandler] : [$this->pspAdmin, $this->pspHandler];
            app(DraftAccess::class)->assignHandler($admin, $this->draft, $handler->id);
        }

        return $party;
    }
}
