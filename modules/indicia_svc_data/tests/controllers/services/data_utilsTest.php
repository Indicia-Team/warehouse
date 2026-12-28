<?php

use PHPUnit\DbUnit\DataSet\YamlDataSet as DbUDataSetYamlDataSet;

require_once 'client_helpers/data_entry_helper.php';
require_once 'client_helpers/submission_builder.php';

class Controllers_Services_Data_Utils_Test extends Indicia_DatabaseTestCase {

  protected $auth;

  public function getDataSet() {
    $ds1 = new DbUDataSetYamlDataSet('modules/phpUnit/config/core_fixture.yaml');
    return $ds1;
  }

  /**
   * Ensure report user has permissions.
   *
   * Since the Bulk verify test uses the Report Engine, ensure that the report
   * user has permissions to select from the tables.
   */
  public static function setUpBeforeClass(): void {
    $db = new Database();
    $db->query('GRANT USAGE ON SCHEMA indicia TO indicia_report_user;');
    $db->query('ALTER DEFAULT PRIVILEGES IN SCHEMA indicia GRANT SELECT ON TABLES TO indicia_report_user;');
    $db->query('GRANT SELECT ON ALL TABLES IN SCHEMA indicia TO indicia_report_user;');
  }

  public function setup(): void {
    // Calling parent::setUp() will build the database fixture.
    parent::setUp();

    $this->auth = data_entry_helper::get_read_write_auth(1, 'password');
    // Make the tokens re-usable.
    $this->auth['write_tokens']['persist_auth'] = TRUE;
  }

  private function getResponse($url, $decodeJson = TRUE) {
    Kohana::log('debug', "Making request to $url");
    $session = curl_init();
    curl_setopt($session, CURLOPT_URL, $url);
    curl_setopt($session, CURLOPT_HEADER, FALSE);
    curl_setopt($session, CURLOPT_RETURNTRANSFER, TRUE);
    $response = curl_exec($session);
    // Valid json response will decode.
    if ($decodeJson) {
      $response = json_decode($response, TRUE);
    }
    Kohana::log('debug', "Received response " . print_r($response, TRUE));
    return $response;
  }

  private function createOccurrence() {
    $array = [
      'website_id' => 1,
      'survey_id' => 1,
      'sample:entered_sref' => 'SU1234',
      'sample:entered_sref_system' => 'osgb',
      'sample:date' => '02/09/2017',
      'occurrence:taxa_taxon_list_id' => 1,
    ];
    $structure = [
      'model' => 'sample',
      'subModels' => [
        'occurrence' => ['fk' => 'sample_id'],
      ],
    ];
    $submission = submission_builder::build_submission($array, $structure);
    $response = data_entry_helper::forward_post_to('sample', $submission, $this->auth['write_tokens']);
    $this->assertTrue(isset($response['success']), 'Submitting a sample did not return success response');
    return (int) $response['success'];
  }

  private function bulkVerify($params, array $extra = []) {
    return helper_base::http_post(
      helper_base::$base_url . 'index.php/services/data_utils/bulk_verify',
      array_merge([
        'report' => 'library/occurrences/filterable_explore_list',
        'params' => json_encode($params),
        'user_id' => 1,
      ], $extra, $this->auth['write_tokens'])
    );
  }


  private function bulkVerifyError(array $params) {
    try {
      $response = helper_base::http_post(
        helper_base::$base_url . 'index.php/services/data_utils/bulk_verify',
        array_merge($params, $this->auth['write_tokens']),
        FALSE
      );
      return $response['output'];
    }
    catch (\IForm\WarehouseRequestException $e) {
      return $e->responseBody;
    }
  }

  private function bulkEdit(array $updates, $occurrenceIds, array $options = []) {
    $response = helper_base::http_post(
      helper_base::$base_url . 'index.php/services/data_utils/bulk_edit',
      array_merge([
        'updates' => json_encode($updates),
        'options' => empty($options) ? '{}' : json_encode($options),
        'occurrence:ids' => is_array($occurrenceIds) ? implode(',', $occurrenceIds) : $occurrenceIds,
        'user_id' => 1,
      ], $this->auth['write_tokens'])
    );
    return json_decode($response['output'], TRUE);
  }

  private function bulkEditError(array $params) {
    try {
      $response = helper_base::http_post(
        helper_base::$base_url . 'index.php/services/data_utils/bulk_edit',
        array_merge($params, $this->auth['write_tokens']),
        FALSE
      );
      return $response['output'];
    }
    catch (\IForm\WarehouseRequestException $e) {
      return $e->responseBody;
    }
  }

  public function testVerifyOccurrence() {
    Kohana::log('debug', "Running unit test, Controllers_Services_Data__Utils_Test::testVerifyOccurrence");
    $array = [
      'website_id' => 1,
      'survey_id' => 1,
      'sample:entered_sref' => 'SU1234',
      'sample:entered_sref_system' => 'osgb',
      'sample:date' => '02/09/2017',
      'occurrence:taxa_taxon_list_id' => 1,
    ];
    $structure = [
      'model' => 'sample',
      'subModels' => [
        'occurrence' => ['fk' => 'sample_id'],
      ],
    ];
    $s = submission_builder::build_submission($array, $structure);
    $r = data_entry_helper::forward_post_to('sample', $s, $this->auth['write_tokens']);

    Kohana::log('debug', "Submission response to sample 1 save " . print_r($r, TRUE));
    $this->assertTrue(
      isset($r['success']),
      'Submitting a sample did not return success response'
    );

    $occId = (int) $r['success'];
    $db = new Database();
    $db->query("UPDATE cache_occurrences_functional SET query='Q' WHERE id=?", [$occId]);
    $before = $db->query('SELECT tracking FROM cache_occurrences_functional WHERE id=?', [$occId])->current();
    $r = helper_base::http_post(
      helper_base::$base_url . 'index.php/services/data_utils/single_verify',
      array_merge([
        'occurrence:id' => $occId,
        'occurrence:record_status' => 'V',
        'occurrence_comment:comment' => 'Automated test verification',
        'user_id' => 1,
      ], $this->auth['write_tokens'])
    );
    $this->assertSame('OK', $r['output']);
    $occ = ORM::factory('occurrence', $occId);
    $this->assertEquals('V', $occ->record_status, 'Saved status incorrect for verification');
    $comment = ORM::factory('occurrence_comment', ['occurrence_id' => $occId]);
    $this->assertEquals(
      'Automated test verification',
      $comment->comment,
      'Saved comment incorrect for verification'
    );
    $this->assertEquals(
      'V',
      $comment->record_status,
      'Saved comment status incorrect for verification'
    );
    // Now test the cache has been updated.
    $sql = <<<SQL
      SELECT o.record_status, o.record_substatus, o.verified_on, o.query, o.tracking, onf.verifier
      FROM cache_occurrences_functional o
      JOIN cache_occurrences_nonfunctional onf on onf.id=o.id
      WHERE o.id=?
    SQL;
    $c = $db->query($sql, [$occId])->result_array(FALSE);
    $this->assertEquals(1, count($c), 'Wrong number of cached occurrences found.');
    $this->assertEquals('V', $c[0]['record_status']);
    $this->assertEquals(NULL, $c[0]['record_substatus']);
    $this->assertEquals('admin, core', $c[0]['verifier']);
    $this->assertNotEquals(NULL, $c[0]['verified_on']);
    $this->assertNull($c[0]['query']);
    $this->assertGreaterThan((int) $before->tracking, (int) $c[0]['tracking']);
  }

  /**
   * A database failure saving the verification comment must undo both updates.
   */
  public function testVerificationRollsBackWhenCommentCannotBeSaved(): void {
    $db = new Database();
    $sql = <<<SQL
      SELECT o.record_status, o.verified_on, c.record_status AS cached_status,
        c.verified_on AS cached_verified_on, c.tracking, n.verifier
      FROM occurrences o
      JOIN cache_occurrences_functional c ON c.id=o.id
      JOIN cache_occurrences_nonfunctional n ON n.id=o.id
      WHERE o.id=1
      SQL;
    $before = $db->query($sql)->result_array(FALSE);
    $this->assertCount(1, $before);

    $comment = 'Verification comment with invalid taxon metadata';
    $response = $this->verificationResponse('list_verify', [
      'occurrence:ids' => '1',
      'occurrence:record_status' => 'V',
      // This field is saved only with the comment and cannot fit an integer.
      'occurrence:taxa_taxon_list_id' => '2147483648',
      'occurrence_comment:comment' => $comment,
      'user_id' => 1,
    ]);

    $this->assertArrayHasKey('error', $response);
    $this->assertSame($before, $db->query($sql)->result_array(FALSE));
    $this->assertEquals(0, $db->query(
      'SELECT count(*) FROM occurrence_comments WHERE occurrence_id=1 AND comment=?',
      [$comment]
    )->current()->count);
  }

  /**
   * Redetermination publishes the new identification and query state at once.
   *
   * @dataProvider redetCommentOptions
   */
  public function testSmallRedetRefreshesSearchCache(?string $comment, string $queryState): void {
    $sampleId = $this->createOccurrence();
    $db = new Database();
    $id = (int) $db->query('SELECT id FROM occurrences WHERE sample_id=?', [$sampleId])->current()->id;
    $db->query(<<<SQL
      INSERT INTO occurrence_comments
        (occurrence_id, comment, query, created_on, updated_on, created_by_id, updated_by_id)
      VALUES (?, 'Please check the identification', true, now(), now(), 1, 1)
      SQL, [$id]);
    $db->query("UPDATE cache_occurrences_functional SET query='Q' WHERE id=?", [$id]);
    $before = $db->query('SELECT tracking FROM cache_occurrences_functional WHERE id=?', [$id])->current();

    $params = $comment === NULL ? [] : ['occurrence_comment:comment' => $comment];
    $this->assertSame('OK', $this->redetOccurrences([$id], $params));

    $row = $db->query(<<<SQL
      SELECT o.taxa_taxon_list_id, c.taxa_taxon_list_id AS cached_taxon_id, c.query, c.tracking
      FROM occurrences o
      JOIN cache_occurrences_functional c ON c.id=o.id
      WHERE o.id=?
      SQL, [$id])->current();
    $this->assertEquals(2, $row->taxa_taxon_list_id);
    $this->assertEquals(2, $row->cached_taxon_id);
    $this->assertSame($queryState, $row->query);
    $this->assertGreaterThan((int) $before->tracking, (int) $row->tracking);
    $this->assertEquals($comment === NULL ? 0 : 1, $db->query(
      'SELECT count(*) FROM occurrence_comments WHERE occurrence_id=? AND redet_taxa_taxon_list_id=2',
      [$id]
    )->current()->count);
    $this->assertEquals(0, $db->query(
      "SELECT count(*) FROM work_queue WHERE task='task_cache_builder_update' AND entity='occurrence' AND record_id=?",
      [$id]
    )->current()->count);
  }

  public static function redetCommentOptions(): array {
    return [
      'with an answer' => ['Identification updated.', 'A'],
      'without an answer' => [NULL, 'Q'],
    ];
  }

  /**
   * A bulk redetermination commits source edits and cache jobs, not cache rows.
   */
  public function testBulkRedetQueuesCacheRefresh(): void {
    $db = new Database();
    $rows = $db->query(<<<SQL
      WITH inserted AS (
        INSERT INTO occurrences (
          sample_id, website_id, taxa_taxon_list_id, record_status,
          created_on, updated_on, created_by_id, updated_by_id
        )
        SELECT 1, 1, 1, 'C', now(), now(), 1, 1 FROM generate_series(1, 21)
        RETURNING id
      )
      SELECT id FROM inserted
      SQL)->result_array(FALSE);
    $ids = array_map('intval', array_column($rows, 'id'));
    $idCsv = implode(',', $ids);
    $queueFilter = "task='task_cache_builder_update' AND entity='occurrence' AND record_id IN ($idCsv)";
    try {
      $db->query(<<<SQL
        INSERT INTO work_queue (task, entity, record_id, cost_estimate, priority, created_on, claimed_by)
        VALUES ('task_cache_builder_update', 'occurrence', ?, 30, 2, now(), NULL),
          ('task_cache_builder_update', 'occurrence', ?, 50, 1, now(), 'test-worker')
        SQL, [$ids[0], $ids[1]]);

      $this->assertSame('OK', $this->redetOccurrences($ids, ['occurrence_comment:comment' => 'Batch redetermination.']));
      $this->assertEquals(21, $db->query(
        "SELECT count(*) FROM occurrences WHERE id IN ($idCsv) AND taxa_taxon_list_id=2"
      )->current()->count);
      $this->assertEquals(21, $db->query(
        "SELECT count(*) FROM occurrence_comments WHERE occurrence_id IN ($idCsv) AND redet_taxa_taxon_list_id=2"
      )->current()->count);
      $this->assertEquals(21, $db->query(
        "SELECT count(*) FROM work_queue WHERE $queueFilter AND claimed_by IS NULL AND priority=1"
      )->current()->count);
      $this->assertEquals(22, $db->query("SELECT count(*) FROM work_queue WHERE $queueFilter")->current()->count);
      $this->assertEquals(30, $db->query(
        "SELECT cost_estimate FROM work_queue WHERE $queueFilter AND record_id=? AND claimed_by IS NULL",
        [$ids[0]]
      )->current()->cost_estimate);
      $this->assertEquals(1, $db->query(
        "SELECT count(*) FROM work_queue WHERE $queueFilter AND record_id=? AND claimed_by='test-worker'",
        [$ids[1]]
      )->current()->count);
      $this->assertEquals(0, $db->query(
        "SELECT count(*) FROM cache_occurrences_functional WHERE id IN ($idCsv)"
      )->current()->count);
    }
    finally {
      $db->query("DELETE FROM work_queue WHERE $queueFilter");
    }
  }

  private function redetOccurrences(array $ids, array $params): string {
    $response = helper_base::http_post(
      helper_base::$base_url . 'index.php/services/data_utils/list_redet',
      array_merge([
        'occurrence:ids' => implode(',', $ids),
        'occurrence:taxa_taxon_list_id' => 2,
        'occurrence:determiner_id' => -1,
        'user_id' => 1,
      ], $params, $this->auth['write_tokens'])
    );
    return $response['output'];
  }

  /**
   * Deny cross-website decisions before writing comments or verification data.
   *
   * The authenticated user is a core admin, but a website token must remain
   * scoped to its website's sharing agreements, regardless of that user role.
   *
   * @param string $action
   *   Verification or redetermination endpoint to exercise.
   *
   * @dataProvider verificationActions
   */
  public function testVerificationRejectsUnsharedWebsite(string $action) {
    $sampleId = $this->createOccurrence();
    $db = new Database();
    $occurrenceId = $db->query('SELECT id FROM occurrences WHERE sample_id=?', [$sampleId])->current()->id;
    $db->query('UPDATE occurrences SET website_id=2 WHERE id=?', [$occurrenceId]);
    $db->query('UPDATE samples SET survey_id=3 WHERE id=?', [$sampleId]);
    $beforeOccurrence = ORM::factory('occurrence', $occurrenceId)->as_array();
    $beforeSample = ORM::factory('sample', $sampleId)->as_array();
    $params = [
      'occurrence:id' => $occurrenceId,
      'occurrence:ids' => (string) $occurrenceId,
      'occurrence:record_status' => 'V',
      'occurrence:taxa_taxon_list_id' => 2,
      'occurrence_comment:comment' => 'Should not be written',
      'sample:id' => $sampleId,
      'sample:record_status' => 'V',
      'sample_comment:comment' => 'Should not be written',
      'user_id' => 1,
    ];
    $response = $this->verificationResponse($action, $params);
    $this->assertArrayHasKey('error', $response);
    $this->assertStringContainsString('permission to verify', $response['error']);
    $this->assertSame($beforeOccurrence, ORM::factory('occurrence', $occurrenceId)->as_array());
    $this->assertSame($beforeSample, ORM::factory('sample', $sampleId)->as_array());
    $this->assertEquals('0', $db->query('SELECT count(*) FROM occurrence_comments WHERE occurrence_id=?', [$occurrenceId])->current()->count);
    $this->assertEquals('0', $db->query('SELECT count(*) FROM sample_comments WHERE sample_id=?', [$sampleId])->current()->count);
  }

  /**
   * @return array
   *   Single/list occurrence decisions, sample decisions, and redeterminations.
   */
  public static function verificationActions(): array {
    return [['single_verify'], ['list_verify'], ['single_verify_sample'], ['list_redet']];
  }

  /**
   * Mixed batches must fail as a whole, without modifying permitted records.
   */
  public function testMixedWebsiteVerificationHasNoPartialUpdates() {
    $ownSampleId = $this->createOccurrence();
    $otherSampleId = $this->createOccurrence();
    $db = new Database();
    $ownId = $db->query('SELECT id FROM occurrences WHERE sample_id=?', [$ownSampleId])->current()->id;
    $otherId = $db->query('SELECT id FROM occurrences WHERE sample_id=?', [$otherSampleId])->current()->id;
    $db->query('UPDATE occurrences SET website_id=2 WHERE id=?', [$otherId]);
    $response = $this->verificationResponse('list_verify', [
      'occurrence:ids' => "$ownId,$otherId",
      'occurrence:record_status' => 'V',
      'occurrence_comment:comment' => 'Should not be written',
      'user_id' => 1,
    ]);
    $this->assertArrayHasKey('error', $response);
    $this->assertEquals('C', ORM::factory('occurrence', $ownId)->record_status);
    $this->assertEquals('C', ORM::factory('occurrence', $otherId)->record_status);
    $this->assertEquals('0', $db->query(
      'SELECT count(*) FROM occurrence_comments WHERE occurrence_id IN (?, ?)',
      [$ownId, $otherId]
    )->current()->count);
  }

  /**
   * Verification sharing must work without a warehouse permission filter.
   */
  public function testVerificationAllowsSharedWebsiteWithoutPermissionFilter() {
    $sampleId = $this->createOccurrence();
    $db = new Database();
    $occurrenceId = $db->query('SELECT id FROM occurrences WHERE sample_id=?', [$sampleId])->current()->id;
    $db->query('UPDATE occurrences SET website_id=2 WHERE id=?', [$occurrenceId]);
    $db->query('UPDATE samples SET survey_id=3 WHERE id=?', [$sampleId]);
    $db->query('UPDATE index_websites_website_agreements SET provide_for_verification=true WHERE from_website_id=2 AND to_website_id=1');
    $response = helper_base::http_post(
      helper_base::$base_url . 'index.php/services/data_utils/single_verify',
      array_merge([
        'occurrence:id' => $occurrenceId,
        'occurrence:record_status' => 'V',
        'user_id' => 1,
      ], $this->auth['write_tokens']),
      FALSE
    );
    $this->assertSame('OK', $response['output']);
    $this->assertEquals('V', ORM::factory('occurrence', $occurrenceId)->record_status);
  }

  /**
   * Call a decision endpoint, retaining JSON failures even with HTTP errors.
   *
   * @param string $action
   *   Data utility action.
   * @param array $params
   *   Decision parameters without authentication fields.
   *
   * @return array
   *   Decoded service error.
   */
  private function verificationResponse(string $action, array $params): array {
    try {
      $response = helper_base::http_post(
        helper_base::$base_url . "index.php/services/data_utils/$action",
        array_merge($params, $this->auth['write_tokens']),
        FALSE
      );
      $body = $response['output'];
    }
    catch (\IForm\WarehouseRequestException $e) {
      $body = $e->responseBody;
    }
    return json_decode($body, TRUE);
  }

  public function testBulkVerifyOccurrence() {
    Kohana::log('debug', "Running unit test, Controllers_Services_Data__Utils_Test::testBulkVerifyOccurrence");
    $array = [
      'website_id' => 1,
      'survey_id' => 1,
      'sample:entered_sref' => 'SU1234',
      'sample:entered_sref_system' => 'osgb',
      'sample:date' => '02/09/2017',
      'occurrence:taxa_taxon_list_id' => 1,
    ];
    $structure = [
      'model' => 'sample',
      'subModels' => [
        'occurrence' => ['fk' => 'sample_id'],
      ],
    ];
    $s = submission_builder::build_submission($array, $structure);
    $r = data_entry_helper::forward_post_to('sample', $s, $this->auth['write_tokens']);

    Kohana::log('debug', "Submission response to sample 1 save " . print_r($r, TRUE));
    $this->assertTrue(
      isset($r['success']),
      'Submitting a sample did not return success response'
    );

    $occId = (int) $r['success'];
    // First, do a dry run.
    $r = helper_base::http_post(
      helper_base::$base_url . 'index.php/services/data_utils/bulk_verify',
      array_merge([
        'report' => 'library/occurrences/filterable_explore_list',
        'params' => json_encode([
          'occurrence_id' => $occId,
        ]),
        'occurrence:record_status' => 'V',
        'user_id' => 1,
        'dryrun' => 'true',
      ], $this->auth['write_tokens'])
    );
    // Check the dry run reports the correct record count and does no update.
    $this->assertEquals('1', $r['output']);
    $occ = ORM::factory('occurrence', $occId);
    $this->assertEquals(
      'C',
      $occ->record_status,
      'Saved status should not be changed for verification dry run.'
    );

    // Now, do a live run.
    $r = helper_base::http_post(
      helper_base::$base_url . 'index.php/services/data_utils/bulk_verify',
      array_merge([
        'report' => 'library/occurrences/filterable_explore_list',
        'params' => json_encode([
          'occurrence_id' => $occId,
        ]),
        'occurrence:record_status' => 'V',
        'user_id' => 1,
      ], $this->auth['write_tokens'])
    );
    $this->assertEquals('1', $r['output']);
    $occ = ORM::factory('occurrence', $occId);
    $this->assertEquals('V', $occ->record_status, 'Saved status incorrect for verification');
    $comment = ORM::factory('occurrence_comment', ['occurrence_id' => $occId]);
    $this->assertEquals(
      'This record is accepted',
      $comment->comment,
      'Saved comment incorrect for verification'
    );
    $this->assertEquals(
      'V',
      $comment->record_status,
      'Saved comment status incorrect for verification'
    );
    // Now test the cache has been updated.
    $sql = <<<SQL
      SELECT o.record_status, o.record_substatus, o.verified_on, onf.verifier
      FROM cache_occurrences_functional o
      JOIN cache_occurrences_nonfunctional onf on onf.id=o.id
      WHERE o.id=?
    SQL;
    $db = new Database();
    $c = $db->query($sql, [$occId])->result_array(FALSE);
    $this->assertEquals(1, count($c), 'Wrong number of cached occurrences found.');
    $this->assertEquals('V', $c[0]['record_status']);
    $this->assertEquals(NULL, $c[0]['record_substatus']);
    $this->assertEquals('admin, core', $c[0]['verifier']);
    $this->assertNotEquals(NULL, $c[0]['verified_on']);
  }

  public function testBulkVerifyRequiresParams() {
    $response = $this->bulkVerifyError([
      'report' => 'library/occurrences/filterable_explore_list',
      'user_id' => 1,
    ]);
    $this->assertStringContainsString('Missing params parameter.', $response);
  }

  public function testBulkVerifyRejectsInvalidParamsJson() {
    $response = $this->bulkVerifyError([
      'report' => 'library/occurrences/filterable_explore_list',
      'params' => '{',
      'user_id' => 1,
    ]);
    $this->assertStringContainsString('valid JSON object', $response);
  }

  public function testBulkVerifyDoesNotReverifyAlreadyVerifiedOccurrence() {
    $occurrenceId = $this->createOccurrence();
    $params = ['occurrence_id' => $occurrenceId];

    $response = $this->bulkVerify($params);
    $this->assertEquals('1', $response['output']);

    $response = $this->bulkVerify($params);
    $this->assertEquals('0', $response['output']);

    $db = new Database();
    $commentCount = $db->query(
      'SELECT count(*) FROM occurrence_comments WHERE occurrence_id=?',
      [$occurrenceId]
    )->current()->count;
    $this->assertEquals('1', $commentCount);
  }

  public function testBulkVerifyAppliesSubstatus() {
    $occurrenceId = $this->createOccurrence();
    $response = $this->bulkVerify(
      ['occurrence_id' => $occurrenceId],
      ['record_substatus' => '2']
    );
    $this->assertEquals('1', $response['output']);

    $occurrence = ORM::factory('occurrence', $occurrenceId);
    $this->assertEquals('V', $occurrence->record_status);
    $this->assertEquals('2', (string) $occurrence->record_substatus);
    $comment = ORM::factory('occurrence_comment', ['occurrence_id' => $occurrenceId]);
    $this->assertEquals('This record is accepted as considered correct', $comment->comment);
    $this->assertEquals('2', (string) $comment->record_substatus);
  }

  public function testBulkEditRejectsMalformedInputs() {
    $response = $this->bulkEditError([
      'updates' => '{',
      'options' => '{}',
      'occurrence:ids' => '1',
      'user_id' => 1,
    ]);
    $this->assertStringContainsString('updates parameter must contain a valid JSON object', $response);

    $response = $this->bulkEditError([
      'updates' => '{}',
      'options' => '[true]',
      'occurrence:ids' => '1',
      'user_id' => 1,
    ]);
    $this->assertStringContainsString('options parameter must contain a valid JSON object', $response);

    $response = $this->bulkEditError([
      'updates' => '{}',
      'options' => '{}',
      'occurrence:ids' => 'not-an-id',
      'user_id' => 1,
    ]);
    $this->assertStringContainsString('Invalid format for occurrence:ids parameter', $response);
  }

  public function testBulkEditUpdatesSampleAndResetsVerification() {
    $occurrenceId = $this->createOccurrence();
    $db = new Database();
    $db->query("UPDATE occurrences SET record_status='V', verified_by_id=1, verified_on=now() WHERE id=?", [$occurrenceId]);

    $response = $this->bulkEdit(['location_name' => 'Bulk edit test location'], $occurrenceId);
    $this->assertEquals('records edited', $response['action']);
    $this->assertEquals(1, $response['affected']['occurrences']);

    $occurrence = ORM::factory('occurrence', $occurrenceId);
    $this->assertEquals('C', $occurrence->record_status);
    $sample = ORM::factory('sample', $occurrence->sample_id);
    $this->assertEquals('Bulk edit test location', $sample->location_name);
  }

  public function testBulkEditCanSkipVerificationReset() {
    $occurrenceId = $this->createOccurrence();
    $db = new Database();
    $db->query("UPDATE occurrences SET record_status='V', verified_by_id=1, verified_on=now() WHERE id=?", [$occurrenceId]);

    $response = $this->bulkEdit(
      ['location_name' => 'Bulk edit skip reverify', 'skip_reverify' => TRUE],
      $occurrenceId
    );
    $this->assertEquals('records edited', $response['action']);

    $this->assertEquals('V', ORM::factory('occurrence', $occurrenceId)->record_status);
  }

}
