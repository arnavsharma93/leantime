<?php

namespace Unit\app\Domain\Comments\Repositories;

use Illuminate\Database\SQLiteConnection;
use Leantime\Domain\Comments\Repositories\Comments;
use Unit\TestCase;

/**
 * A to-do's Discussion must still show the replies counted on its card after a deletion.
 */
class DeleteCommentTest extends TestCase
{
    private SQLiteConnection $connection;

    private Comments $comments;

    /** Use the same case-insensitive module comparison as the other repository fixtures. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE zp_comment (
            id INTEGER PRIMARY KEY, module TEXT COLLATE NOCASE, text TEXT, date TEXT, moduleId INTEGER,
            userId INTEGER, commentParent INTEGER, status TEXT
        )');
        $this->connection->statement('CREATE TABLE zp_user (
            id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, profileId INTEGER, modified TEXT
        )');
        $this->connection->table('zp_user')->insert([['id' => 1], ['id' => 2]]);

        $this->comments = (new \ReflectionClass(Comments::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Comments::class, 'db'))->setValue($this->comments, $this->connection);
    }

    /** Seed saved rows, including parent links that older versions accepted. */
    private function addComment(int $id, int $parent = 0, int $moduleId = 5, string $module = 'ticket'): void
    {
        $this->connection->table('zp_comment')->insert([
            'id' => $id, 'module' => $module, 'text' => "comment $id", 'date' => '2026-12-01 10:00:00',
            'moduleId' => $moduleId, 'userId' => $parent ? 2 : 1, 'commentParent' => $parent, 'status' => '',
        ]);
    }

    /** The replies belong to another author and remain readable under their original ids. */
    public function test_deleting_a_ticket_comment_keeps_its_replies_visible_and_counted(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        $this->addComment(3, parent: 1);

        $this->assertTrue($this->comments->deleteComment(1));

        $visible = $this->comments->getComments('ticket', 5);
        $this->assertSame(2, $this->comments->countComments('ticket', 5));
        $this->assertEquals([2 => 'comment 2', 3 => 'comment 3'], array_column($visible, 'text', 'id'));
        $this->assertEquals([2, 2], array_column($visible, 'userId'));
    }

    /** Deleting one reply leaves its sibling in the original thread. */
    public function test_deleting_a_reply_keeps_the_comment_and_the_other_replies(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        $this->addComment(3, parent: 1);

        $this->assertTrue($this->comments->deleteComment(2));
        $this->assertEquals([1], array_column($this->comments->getComments('ticket', 5), 'id'));
        $this->assertEquals([3], array_column($this->comments->getReplies(1), 'id'));
    }

    /** Neither a matching parent id alone nor a case-insensitive module match is enough. */
    public function test_unrelated_threads_and_legacy_links_are_untouched(): void
    {
        $this->addComment(1);
        $this->addComment(2, parent: 1);
        $this->addComment(3);
        $this->addComment(4, parent: 3);
        $this->addComment(5, parent: 1, moduleId: 6);
        $this->addComment(6, parent: 1, module: 'idea');
        $this->addComment(7, parent: 1, module: 'TICKET');

        $this->assertTrue($this->comments->deleteComment(1));
        $this->assertEquals([2 => 0, 3 => 0, 4 => 3, 5 => 1, 6 => 1, 7 => 1],
            $this->connection->table('zp_comment')->pluck('commentParent', 'id')->all());
    }

    /** A missing parent must not trigger a rewrite of old data. */
    public function test_deleting_a_missing_comment_returns_false(): void
    {
        $this->addComment(1, parent: 99);

        $this->assertFalse($this->comments->deleteComment(99));
        $this->assertEquals([1], array_column($this->comments->getReplies(99), 'id'));
    }

    /** The parent can disappear after the service validates it but before the insert. */
    public function test_a_late_reply_cannot_recreate_the_hidden_thread(): void
    {
        $this->addComment(1);
        $reply = [
            'text' => 'reply', 'date' => '2026-12-01 10:00:00', 'userId' => 2,
            'moduleId' => 5, 'commentParent' => 1,
        ];

        $this->assertNotFalse($this->comments->addComment($reply, 'ticket'));
        $this->assertTrue($this->comments->deleteComment(1));
        $this->assertFalse($this->comments->addComment($reply, 'ticket'));
        $this->assertSame(1, $this->comments->countComments('ticket', 5));
    }
}
