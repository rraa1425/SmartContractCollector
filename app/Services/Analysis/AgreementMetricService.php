<?php

namespace App\Services\Analysis;

use App\Models\AnalysisTool;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use Illuminate\Support\Collection;

/**
 * Statistical agreement metrics computed from App\Models\AgreementRecord's
 * per-tool vote breakdown (see App\Services\Analysis\AgreementRecordService,
 * which must run first). Every metric that cannot be computed validly
 * (division by zero, degenerate/no-variance input) returns null with an
 * explicit reason — never a fabricated number.
 */
class AgreementMetricService
{
    /**
     * Percent agreement between every pair of tools that both voted
     * (positive/negative — never counting a tool that did not succeed) on
     * at least one shared (contract, category_code) subject.
     *
     * @return array<string, array{tool_a: string, tool_b: string, agreed: int, total: int, agreement_rate: ?float}>
     */
    public function pairwiseAgreement(Dataset $dataset, string $taxonomy = 'swc'): array
    {
        $votes = $this->voteMatrix($dataset, $taxonomy);
        $tools = AnalysisTool::query()->whereIn('id', $this->allVotingToolIds($votes))->get()->keyBy('id');
        $toolIds = $tools->keys()->values();

        $results = [];

        for ($i = 0; $i < $toolIds->count(); $i++) {
            for ($j = $i + 1; $j < $toolIds->count(); $j++) {
                $toolA = $toolIds[$i];
                $toolB = $toolIds[$j];
                $agreed = 0;
                $total = 0;

                foreach ($votes as $subjectVotes) {
                    if (! array_key_exists($toolA, $subjectVotes) || ! array_key_exists($toolB, $subjectVotes)) {
                        continue;
                    }

                    $total++;

                    if ($subjectVotes[$toolA] === $subjectVotes[$toolB]) {
                        $agreed++;
                    }
                }

                $key = $toolA.'-'.$toolB;
                $results[$key] = [
                    'tool_a' => $tools[$toolA]->name,
                    'tool_b' => $tools[$toolB]->name,
                    'agreed' => $agreed,
                    'total' => $total,
                    'agreement_rate' => $total > 0 ? $agreed / $total : null,
                ];
            }
        }

        return $results;
    }

    /**
     * Cohen's kappa treating Group A and Group B as two raters: a subject
     * (contract, category_code) is "positive" for a group if at least one
     * of that group's voting tools voted positive, "negative" if at least
     * one voted and all voted negative, and excluded entirely if neither
     * group had a voting tool on that subject.
     *
     * κ = (p_o − p_e) / (1 − p_e). Returns null (with a reason) when there
     * are no comparable subjects, or when p_e = 1 (both raters show zero
     * variance — kappa is mathematically undefined, not zero).
     *
     * @return array{kappa: ?float, subjects: int, reason: ?string}
     */
    public function groupCohenKappa(Dataset $dataset, string $taxonomy = 'swc'): array
    {
        $votes = $this->voteMatrix($dataset, $taxonomy);
        $tools = AnalysisTool::query()->whereIn('id', $this->allVotingToolIds($votes))->get()->keyBy('id');

        $groupAVotes = [];
        $groupBVotes = [];

        foreach ($votes as $subjectVotes) {
            $a = $this->groupVote($subjectVotes, $tools, AnalysisTool::GROUP_A);
            $b = $this->groupVote($subjectVotes, $tools, AnalysisTool::GROUP_B);

            if ($a === null || $b === null) {
                continue;
            }

            $groupAVotes[] = $a;
            $groupBVotes[] = $b;
        }

        $n = count($groupAVotes);

        if ($n === 0) {
            return ['kappa' => null, 'subjects' => 0, 'reason' => 'no_comparable_subjects'];
        }

        $agree = 0;
        $aPositive = 0;
        $bPositive = 0;

        for ($i = 0; $i < $n; $i++) {
            if ($groupAVotes[$i] === $groupBVotes[$i]) {
                $agree++;
            }

            $aPositive += $groupAVotes[$i] ? 1 : 0;
            $bPositive += $groupBVotes[$i] ? 1 : 0;
        }

        $po = $agree / $n;
        $pAPositive = $aPositive / $n;
        $pBPositive = $bPositive / $n;
        $pe = ($pAPositive * $pBPositive) + ((1 - $pAPositive) * (1 - $pBPositive));

        if (abs(1 - $pe) < 1e-9) {
            return ['kappa' => null, 'subjects' => $n, 'reason' => 'undefined_zero_variance'];
        }

        return ['kappa' => ($po - $pe) / (1 - $pe), 'subjects' => $n, 'reason' => null];
    }

    /**
     * Fleiss' kappa across every voting tool (each tool is one "rater",
     * each subject a (contract, category_code) pair, each rater's category
     * is simply "positive"/"negative"). Requires at least 2 raters to have
     * voted on a subject for that subject to count, and at least one
     * usable subject overall — otherwise null with a reason.
     *
     * @return array{kappa: ?float, subjects: int, raters: int, reason: ?string}
     */
    public function fleissKappa(Dataset $dataset, string $taxonomy = 'swc'): array
    {
        $votes = $this->voteMatrix($dataset, $taxonomy);
        $raterCount = $this->allVotingToolIds($votes)->count();

        if ($raterCount < 2) {
            return ['kappa' => null, 'subjects' => 0, 'raters' => $raterCount, 'reason' => 'fewer_than_two_raters'];
        }

        // Only subjects where every voting tool for the dataset actually
        // voted are used, so each subject has the same rater count n —
        // the standard Fleiss' kappa requirement.
        $usableSubjects = array_values(array_filter($votes, fn ($subjectVotes) => count($subjectVotes) === $raterCount));

        $n = count($usableSubjects);

        if ($n === 0) {
            return ['kappa' => null, 'subjects' => 0, 'raters' => $raterCount, 'reason' => 'no_fully_rated_subjects'];
        }

        $totalPositive = 0;
        $totalNegative = 0;
        $sumPi = 0.0;

        foreach ($usableSubjects as $subjectVotes) {
            $positive = count(array_filter($subjectVotes));
            $negative = $raterCount - $positive;

            $totalPositive += $positive;
            $totalNegative += $negative;

            $sumPi += ($positive * ($positive - 1) + $negative * ($negative - 1)) / ($raterCount * ($raterCount - 1));
        }

        $pBar = $sumPi / $n;
        $pPositive = $totalPositive / ($n * $raterCount);
        $pNegative = $totalNegative / ($n * $raterCount);
        $pBarE = ($pPositive ** 2) + ($pNegative ** 2);

        if (abs(1 - $pBarE) < 1e-9) {
            return ['kappa' => null, 'subjects' => $n, 'raters' => $raterCount, 'reason' => 'undefined_zero_variance'];
        }

        return ['kappa' => ($pBar - $pBarE) / (1 - $pBarE), 'subjects' => $n, 'raters' => $raterCount, 'reason' => null];
    }

    /**
     * One bulk query producing, per (contract, category_code) subject, a
     * map of tool_id => bool (true = positive) for every tool that
     * genuinely succeeded on that contract — built from AgreementRecord's
     * own stored evidence, never re-querying normalized_findings/
     * analysis_contract_runs again.
     *
     * @return list<array<int, bool>>
     */
    private function voteMatrix(Dataset $dataset, string $taxonomy): array
    {
        return \App\Models\AgreementRecord::query()
            ->where('dataset_id', $dataset->id)
            ->where('taxonomy', $taxonomy)
            ->get(['evidence'])
            ->map(function ($record) {
                $votes = [];

                foreach ($record->evidence['tool_votes'] ?? [] as $toolId => $vote) {
                    if ($vote === 'positive' || $vote === 'negative') {
                        $votes[(int) $toolId] = $vote === 'positive';
                    }
                }

                return $votes;
            })
            ->filter(fn ($votes) => count($votes) > 0)
            ->values()
            ->all();
    }

    /**
     * @param  list<array<int, bool>>  $votes
     * @return Collection<int, int>
     */
    private function allVotingToolIds(array $votes): Collection
    {
        $ids = [];

        foreach ($votes as $subjectVotes) {
            foreach (array_keys($subjectVotes) as $toolId) {
                $ids[$toolId] = true;
            }
        }

        return collect(array_keys($ids));
    }

    /**
     * @param  array<int, bool>  $subjectVotes
     * @param  \Illuminate\Support\Collection<int, AnalysisTool>  $tools
     */
    private function groupVote(array $subjectVotes, Collection $tools, string $groupKey): ?bool
    {
        $groupVotes = [];

        foreach ($subjectVotes as $toolId => $vote) {
            if (($tools[$toolId]->group_key ?? null) === $groupKey) {
                $groupVotes[] = $vote;
            }
        }

        return $groupVotes === [] ? null : in_array(true, $groupVotes, true);
    }
}
