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

        CREATE TEMP TABLE occurrence_comments AS
        SELECT co.id * 10 + c.id AS id, co.id AS occurrence_id, c.created_by_id,
          c.comment, c.record_status, c.query, c.confidential,
          CASE WHEN c.id < 4 THEN TIMESTAMP '2020-01-01' ELSE TIMESTAMP '2020-01-02' END AS created_on,
          false AS deleted, false AS auto_generated, NULL::text AS generated_by,
          NULL::text AS generated_by_subtype, NULL::integer AS redet_taxa_taxon_list_id
        FROM cache_occurrences_functional co
        CROSS JOIN (VALUES
          (1, 3, 'Previous verification', 'V', false, false),
          (2, 4, 'Previous query', NULL, true, false),
          (3, 5, 'Previous comment', NULL, false, false),
          (4, 2, 'Non-confidential reply', NULL, false, false),
          (5, 2, 'Confidential reply', NULL, false, true)
        ) AS c(id, created_by_id, comment, record_status, query, confidential);

        CREATE TEMP TABLE users AS
        SELECT 2 AS id, 'test-owner' AS username, 2 AS person_id;

        CREATE TEMP TABLE people AS
        SELECT 2 AS id, 'Test' AS first_name, 'Owner' AS surname;

        CREATE TEMP TABLE notifications (id integer, linked_id integer, source_type text, source_detail text);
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

}
