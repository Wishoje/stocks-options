<?php

namespace App\Jobs;

use App\Models\SocialPost;
use App\Support\Social\SocialWorkflow;
use DomainException;

class PublishSocialPost extends SocialJob
{
    public int $timeout = 150;

    public function __construct(public int $postId)
    {
        parent::__construct();
    }

    public function handle(SocialWorkflow $workflow): void
    {
        $post = SocialPost::find($this->postId);
        if (! $post || $post->status !== 'approved') {
            return;
        }
        try {
            $workflow->publish($post);
        } catch (DomainException $e) {
            $post->update(['issue' => $e->getMessage()]);
        }
    }
}
