<?php

namespace Tests\Models;

use Kirschbaum\Commentions\Comment as BaseComment;

class Comment extends BaseComment
{
    public function getAttachmentsDirectory(): string
    {
        return "posts/{$this->commentable_id}/comments";
    }
}
