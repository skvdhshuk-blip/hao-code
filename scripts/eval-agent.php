<?php

declare(strict_types=1);

/**
 * A fixed, offline set of observable agent tasks. Reuse the PHPUnit fixtures and
 * their assertions. A missing, skipped or duplicated task must not raise the score.
 */
$cases = [
    'structured.side_effects' => 'test_correction_and_calls_after_submission_cannot_repeat_a_side_effect',
    'structured.mixed_batch' => 'test_an_initial_mixed_submit_batch_and_a_write_after_invalid_submit_are_blocked',
    'structured.json_types' => 'test_structured_preserves_json_object_and_array_identity',
    'billing.compaction' => 'test_compaction_is_billed_before_the_next_model_request',
    'billing.warning' => 'test_stream_reports_the_budget_warning_separately_from_exhaustion',
    'billing.cancel' => 'test_cancellation_after_reported_input_keeps_the_usage_in_the_total',
    'plan.enter' => 'test_enter_plan_enforces_read_only_and_auto_exit_survives_budget_binding',
    'plan.approve' => 'test_human_approval_of_a_dynamically_entered_plan_can_start_implementation',
    'plan.follow_up' => 'test_approved_plan_stays_approved_on_the_same_conversation',
    'skill.resume' => 'test_approved_skill_is_delivered_once_and_preserved_on_next_resume',
    'mcp.named' => 'test_sdk_run_registers_and_calls_mcp_tools_from_configured_cwd',
    'mcp.wildcard' => 'test_wildcard_quarantines_only_invalid_mcp_schema_with_safe_diagnostic',
    'mcp.search' => 'test_tool_search_reveals_a_deferred_mcp_tool_on_the_next_request',
    'agent.child_budget' => 'test_child_agent_budget_exhaustion_reaches_the_tool_event',
    'team.round' => 'test_only_the_result_of_the_latest_dispatch_can_satisfy_await',
    'background.notification' => 'test_failed_request_before_delivery_does_not_consume_background_completion',
    'background.lost_worker' => 'test_next_controller_detects_a_lost_worker_before_admission_and_reports_failure',
    'task.ownership' => 'test_tasks_created_by_tools_are_scoped_to_the_creating_session',
    'goal.turn_limit' => 'test_limit_final_answer_drains_queued_work_and_checks_the_goal_without_tools',
    'goal.submission' => 'test_submitted_answer_is_reviewed_with_only_the_submission_tool',
    'goal.verify' => 'test_host_can_verify_a_goal_without_an_extra_model_call_and_reject_an_unmet_goal',
    'goal.resume' => 'test_host_verification_survives_approval_without_resetting_the_retry_limit',
    'memory.chinese' => 'test_chinese_memory_uses_characters_and_an_oversized_row_does_not_hide_later_entries',
    'memory.local' => 'test_default_summaries_stay_local_even_if_a_provider_key_is_present',
    'lsp.workspace' => 'test_tool_distinguishes_empty_results_from_rpc_errors_and_isolates_project_roots',
];

$directory = sys_get_temp_dir().'/hao-eval-'.bin2hex(random_bytes(8));
if (! mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create an isolated evaluation directory.');
}
$json = in_array('--json', $argv, true);
$report = $directory.'/results.xml';
try {
    $process = proc_open([
        PHP_BINARY, '-d', 'memory_limit=-1', 'vendor/bin/phpunit',
        '--exclude-group', 'live', '--no-progress', '--do-not-cache-result',
        '--filter', '/::(?:'.implode('|', $cases).')$/', '--log-junit', $report,
    ], [STDIN, STDERR, STDERR], $pipes, dirname(__DIR__), [
        'HOME' => $directory, 'TMPDIR' => $directory, 'PATH' => getenv('PATH'),
        'LANG' => 'en_US.UTF-8',
    ]);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start PHPUnit.');
    }
    $exit = proc_close($process);
    $xml = new DOMDocument();
    if (! is_file($report) || ! $xml->load($report, LIBXML_NONET)) {
        throw new RuntimeException('No evaluation report. Install development dependencies with composer install.');
    }

    $results = [];
    $passed = 0;
    $xpath = new DOMXPath($xml);
    foreach ($cases as $id => $method) {
        $nodes = $xpath->query("//testcase[@name='{$method}']");
        $node = $nodes->item(0);
        $status = match (true) {
            $node === null => 'missing',
            $nodes->length > 1 => 'duplicate',
            $xpath->query('failure|error', $node)->length > 0 => 'failed',
            $xpath->query('skipped', $node)->length > 0 => 'skipped',
            default => 'passed',
        };
        $passed += (int) ($status === 'passed');
        $ms = $node === null ? null : round(1000 * (float) $node->getAttribute('time'), 1);
        $results[$id] = ['status' => $status, 'ms' => $ms, 'test' => $method];
        if (! $json) {
            printf("%-30s %-10s %s\n", $id, $status, $ms === null ? '-' : $ms.' ms');
        }
    }
    $total = count($cases);
    $rate = round($passed / $total, 4);
    echo $json
        ? json_encode(compact('passed', 'total', 'rate', 'results'), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL
        : sprintf("Offline tasks passed: %d/%d (%.2f%%)\n", $passed, $total, $rate * 100);
} finally {
    $files = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
}
exit($exit === 0 && $passed === $total ? 0 : 1);
