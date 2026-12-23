<?php

use PHPUnit\Framework\TestCase;

/**
 * Integration coverage for verification and comment notification recipients.
 */
class PostgreSQLNotificationsTest extends TestCase {

  public function testPriorParticipationDoesNotExposeConfidentialComments() {
    $db = new Database();
    $db->query('BEGIN');
    try {
      $this->createNotificationFixture($db);
      $db->query(<<<'SQL'
        WITH participants (id, created_by_id, comment, record_status, query, confidential) AS (VALUES
          (1, 3, 'Previous verification', 'V', false, false),
          (2, 4, 'Previous query', NULL, true, false),
          (3, 5, 'Previous comment', NULL, false, false),
          (4, 2, 'Non-confidential reply', NULL, false, false),
          (5, 2, 'Confidential reply', NULL, false, true)
        )
        INSERT INTO occurrence_comments (id, occurrence_id, created_by_id, comment, record_status, query, confidential, created_on)
        SELECT co.id * 10 + c.id AS id, co.id AS occurrence_id, c.created_by_id,
          c.comment, c.record_status, c.query, c.confidential,
          CASE WHEN c.id < 4 THEN TIMESTAMP '2020-01-01' ELSE TIMESTAMP '2020-01-02' END
        FROM cache_occurrences_functional co
        CROSS JOIN participants c;
      SQL);
      $recipients = [];
      foreach (postgreSQL::selectVerificationAndCommentNotifications('2020-01-02', '2020-01-03', $db) as $row) {
        $recipients[] = "$row->id:$row->notify_user_id:$row->comment";
      }

      $this->assertEqualsCanonicalizing([
        '1:3:Non-confidential reply',
        '1:4:Non-confidential reply',
        '1:5:Non-confidential reply',
        '2:3:Non-confidential reply',
        '2:4:Non-confidential reply',
      ], $recipients);
    }
    finally {
      $db->query('ROLLBACK');
    }
  }

  public function testOnlyVerificationByCommentAuthorSuppressesRecorderNotification() {
    $db = new Database();
    $db->query('BEGIN');
    try {
      $this->createNotificationFixture($db);
      $db->query(<<<'SQL'
        UPDATE cache_occurrences_functional
        SET verified_on='2020-01-02 12:00:00', record_status='V'
        WHERE id=1;

        INSERT INTO occurrence_comments (id, occurrence_id, created_by_id, comment, created_on,
          record_status, query, redet_taxa_taxon_list_id)
        VALUES
          (11, 1, 3, 'Independent comment', '2020-01-02 09:00:00', NULL, false, NULL),
          (12, 1, 3, 'Independent query', '2020-01-02 10:00:00', NULL, true, NULL),
          (13, 1, 3, 'Independent redetermination', '2020-01-02 11:00:00', NULL, false, 1),
          (14, 1, 4, 'Comment accompanying verification', '2020-01-02 12:00:00', NULL, false, NULL),
          (15, 1, 4, 'Accepted', '2020-01-02 12:00:00', 'V', false, NULL);
      SQL);
      $recorderNotifications = [];
      foreach (postgreSQL::selectVerificationAndCommentNotifications('2020-01-02', '2020-01-03', $db) as $row) {
        if ($row->record_owner === 't') {
          $recorderNotifications[] = "$row->notify_user_id:$row->source_type:$row->source_detail";
        }
      }

      $this->assertEqualsCanonicalizing([
        '2:C:oc_id:11',
        '2:Q:oc_id:12',
        '2:RD:oc_id:13',
        '2:V:oc_id:15',
      ], $recorderNotifications);
    }
    finally {
      $db->query('ROLLBACK');
    }
  }

  public function testRetrySelectsOnlyRecipientsWithoutAnExistingNotification() {
    $db = new Database();
    $db->query('BEGIN');
    try {
      $this->createNotificationFixture($db);
      $db->query(<<<'SQL'
        WITH comments (id, created_by_id, comment, created_on) AS (VALUES
          (11, 3, 'First previous comment', TIMESTAMP '2020-01-01 09:00:00'),
          (12, 4, 'Second previous comment', TIMESTAMP '2020-01-01 10:00:00'),
          (13, 2, 'Reply to both commenters', TIMESTAMP '2020-01-02 09:00:00')
        )
        INSERT INTO occurrence_comments (id, occurrence_id, created_by_id, comment, created_on)
        SELECT id, 1, created_by_id, comment, created_on FROM comments;

        INSERT INTO notifications (id, linked_id, user_id, source_type, source_detail)
        VALUES (1, 1, 3, 'C', 'oc_id:13');
      SQL);
      $notifications = [];
      foreach (postgreSQL::selectVerificationAndCommentNotifications('2020-01-02', '2020-01-03', $db) as $row) {
        $notifications[] = "$row->notify_user_id:$row->source_type:$row->source_detail";
      }

      $this->assertSame(['4:C:oc_id:13'], $notifications);
    }
    finally {
      $db->query('ROLLBACK');
    }
  }

  public function testVerificationNotificationsUseTheDecisionFromEachComment() {
    $db = new Database();
    $db->query('BEGIN');
    try {
      $this->createNotificationFixture($db);
      $db->query(<<<'SQL'
        UPDATE cache_occurrences_functional
        SET verified_on='2020-01-02 12:00:00', record_status='R', record_substatus=2
        WHERE id=1;

        INSERT INTO occurrence_comments (id, occurrence_id, created_by_id, comment, created_on,
          record_status, record_substatus)
        VALUES
          (11, 1, 3, 'Previous comment', '2020-01-01 09:00:00', NULL, NULL),
          (12, 1, 4, 'Published decision', '2020-01-02 09:00:00', 'V', 1),
          (13, 1, 4, 'Decision without a substatus', '2020-01-02 10:00:00', 'V', NULL),
          (14, 1, 4, 'Revised decision', '2020-01-02 12:00:00', 'R', 2),
          (15, 1, 4, 'Follow-up comment', '2020-01-02 13:00:00', NULL, NULL);
      SQL);
      $decisions = [];
      foreach (postgreSQL::selectVerificationAndCommentNotifications('2020-01-02', '2020-01-03', $db) as $row) {
        $decisions["$row->notify_user_id:$row->source_detail"] = [$row->record_status, $row->record_substatus];
      }

      ksort($decisions);
      $this->assertSame([
        '2:oc_id:12' => ['V', '1'],
        '2:oc_id:13' => ['V', NULL],
        '2:oc_id:14' => ['R', '2'],
        '3:oc_id:12' => ['V', '1'],
        '3:oc_id:13' => ['V', NULL],
        '3:oc_id:14' => ['R', '2'],
        '3:oc_id:15' => ['R', '2'],
      ], $decisions);
    }
    finally {
      $db->query('ROLLBACK');
    }
  }

  private function createNotificationFixture(Database $db): void {
    $db->query(<<<'SQL'
      CREATE TEMP TABLE cache_occurrences_functional AS
      SELECT id, 2 AS created_by_id, 1 AS sample_id, 1 AS taxa_taxon_list_id,
        'test-taxon' AS taxa_taxon_list_external_key, DATE '2020-01-01' AS date_start,
        DATE '2020-01-01' AS date_end, 'D' AS date_type, NULL::timestamp AS verified_on,
        'C' AS record_status, NULL::integer AS record_substatus,
        TIMESTAMP '2020-01-02' AS updated_on, confidential, false AS training
      FROM (VALUES (1, false), (2, true)) AS records(id, confidential);

      CREATE TEMP TABLE cache_samples_nonfunctional AS
      SELECT 1 AS id, 'AB12' AS public_entered_sref;

      CREATE TEMP TABLE cache_taxa_taxon_lists AS
      SELECT 1 AS id, 'Test taxon' AS taxon, 'lat' AS language_iso,
        'Test taxon' AS preferred_taxon, NULL::text AS default_common_name;

      CREATE TEMP TABLE occurrences AS
      SELECT id, NULL::integer AS verified_by_id FROM cache_occurrences_functional;

      CREATE TEMP TABLE occurrence_comments (
        id integer, occurrence_id integer, created_by_id integer, comment text, created_on timestamp,
        record_status text, record_substatus integer, query boolean DEFAULT false, confidential boolean DEFAULT false,
        deleted boolean DEFAULT false, auto_generated boolean DEFAULT false, generated_by text,
        generated_by_subtype text, redet_taxa_taxon_list_id integer
      );

      CREATE TEMP TABLE users AS
      SELECT id, username, id AS person_id
      FROM (VALUES (2, 'test-owner'), (3, 'test-commenter'), (4, 'test-verifier')) AS actors(id, username);

      CREATE TEMP TABLE people AS
      SELECT id, 'Test' AS first_name, username AS surname FROM users;

      CREATE TEMP TABLE notifications (id integer, linked_id integer, user_id integer, source_type text, source_detail text);
    SQL);
  }

}
