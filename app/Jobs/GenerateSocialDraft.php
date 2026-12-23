<?php

namespace App\Jobs;

use App\Support\Social\SocialWorkflow;
use Illuminate\Contracts\Queue\ShouldBeUnique;

class GenerateSocialDraft extends SocialJob implements ShouldBeUnique
{
    public int $timeout = 180;

    public int $uniqueFor = 300;

    public function __construct(public string $session, public string $slot)
    {
        parent::__construct();
    }

    public function uniqueId(): string
    {
        return $this->session.':'.$this->slot;
    }

    public function handle(SocialWorkflow $workflow): void
    {
        $workflow->generate($this->session, $this->slot);
    }
}
