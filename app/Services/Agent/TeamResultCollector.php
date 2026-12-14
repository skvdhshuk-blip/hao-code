<?php

namespace HaoCode\Services\Agent;

final class TeamResultCollector
{
    public function __construct(
        private readonly TeamManager $teamManager,
        private readonly BackgroundAgentManager $backgroundAgentManager,
    ) {}

    /** @return array<string, mixed>|null */
    public function collect(string $name): ?array
    {
        $team = $this->teamManager->get($name);
        if ($team === null) {
            return null;
        }

        $members = [];
        $summary = ['total' => 0, 'succeeded' => 0, 'failed' => 0, 'pending' => 0];

        foreach ($team['members'] ?? [] as $member) {
            $agent = $this->backgroundAgentManager->refreshStatus($member['agent_id']);
            $status = $agent['status'] ?? 'unknown';
            $result = BackgroundAgentManager::currentResult($agent ?? []);
            $error = $agent['error'] ?? null;
            $waitingForInput = $status === 'waiting_for_input';
            $outcome = match ($status) {
                'pending', 'running', 'waiting_for_input' => 'pending',
                'idle', 'completed' => is_string($result) && trim($result) !== ''
                    ? 'succeeded'
                    : ($status === 'completed' ? 'failed' : 'pending'),
                default => 'failed',
            };

            $summary['total']++;
            $summary[$outcome]++;
            $members[] = [
                'role' => $member['role'],
                'agent_id' => $member['agent_id'],
                'agent_type' => $member['agent_type'] ?? 'general-purpose',
                'status' => $status,
                'outcome' => $outcome,
                'termination_reason' => $outcome === 'pending' ? null : ($agent['termination_reason'] ?? null),
                'requested_round' => ($agent['active_round'] ?? 1) + ($agent['pending_messages'] ?? 0),
                'result_round' => $agent['result_round'] ?? ($result !== null ? 1 : null),
                'result' => $result,
                'error' => $error,
                'pending_interrupt' => $waitingForInput ? ($agent['pending_interrupt'] ?? null) : null,
                'child_session_id' => $waitingForInput ? ($agent['child_session_id'] ?? null) : null,
            ];
        }

        return ['team' => $name, 'summary' => $summary, 'members' => $members];
    }
}
