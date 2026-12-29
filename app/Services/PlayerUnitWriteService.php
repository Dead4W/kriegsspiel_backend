<?php

namespace App\Services;

use App\Enums\TeamEnum;

/**
 * What a player key may write onto a unit.
 *
 * Own units are the player's force. A hypothetical opponent is a marker the
 * player put down to read vision: it stays on that board, ignores spawn rects
 * and unit limits, and is never copied onto the umpire's army. A real enemy
 * that appeared through sight is neither, and a player may not rewrite it.
 */
class PlayerUnitWriteService
{
    public function isPlayerTeam(TeamEnum|string|null $team): bool
    {
        $teamValue = $this->teamValue($team);
        return in_array($teamValue, [TeamEnum::RED->value, TeamEnum::BLUE->value], true);
    }

    public function isHypotheticalOpponent(array $unit, TeamEnum|string|null $playerTeam): bool
    {
        if (!$this->isPlayerTeam($playerTeam)) {
            return false;
        }
        if (($unit['hypothetical'] ?? false) !== true) {
            return false;
        }

        $unitTeam = (string) ($unit['team'] ?? '');
        if (!in_array($unitTeam, [TeamEnum::RED->value, TeamEnum::BLUE->value], true)) {
            return false;
        }

        return $unitTeam !== $this->teamValue($playerTeam);
    }

    public function playerMayCreate(array $unit, TeamEnum|string|null $playerTeam): bool
    {
        if (!$this->isPlayerTeam($playerTeam)) {
            return true;
        }

        $unitTeam = (string) ($unit['team'] ?? '');
        if ($unitTeam === $this->teamValue($playerTeam)) {
            return true;
        }

        return $this->isHypotheticalOpponent($unit, $playerTeam);
    }

    public function playerMayUpdate(array $stored, array $incoming, TeamEnum|string|null $playerTeam): bool
    {
        if (!$this->isPlayerTeam($playerTeam)) {
            return true;
        }

        if ($this->isHypotheticalOpponent($stored, $playerTeam)) {
            $incomingTeam = (string) ($incoming['team'] ?? $stored['team'] ?? '');
            return $incomingTeam === (string) ($stored['team'] ?? '');
        }

        return (string) ($stored['team'] ?? '') === $this->teamValue($playerTeam);
    }

    public function playerMayDelete(array $stored, TeamEnum|string|null $playerTeam): bool
    {
        if (!$this->isPlayerTeam($playerTeam)) {
            return true;
        }
        if ((string) ($stored['team'] ?? '') === $this->teamValue($playerTeam)) {
            return true;
        }

        return $this->isHypotheticalOpponent($stored, $playerTeam);
    }

    /**
     * Stamp the hypothetical flag the board is allowed to keep.
     *
     * A player may mark only the other side. The umpire's units are the real
     * army, so the flag is dropped there.
     */
    public function normalizeHypotheticalFlag(array $unit, TeamEnum|string|null $writerTeam, ?array $stored = null): array
    {
        if ($stored !== null && $this->isHypotheticalOpponent($stored, $writerTeam)) {
            $unit['hypothetical'] = true;
            $unit['team'] = $stored['team'] ?? $unit['team'] ?? null;
            return $unit;
        }

        if ($this->isHypotheticalOpponent($unit, $writerTeam)) {
            $unit['hypothetical'] = true;
            return $unit;
        }

        unset($unit['hypothetical']);
        return $unit;
    }

    /**
     * Stamp the scripted flag the board is allowed to keep.
     *
     * It is decided once, when a side raises the unit, and only an automated
     * account may ask for it. Every later write, the umpire's included, keeps
     * what was decided then.
     */
    public function normalizeScriptedFlag(
        array $unit,
        TeamEnum|string|null $writerTeam,
        bool $isAutomatedAccount,
        ?array $stored = null,
    ): array {
        $isScripted = $stored !== null
            ? ($stored['scripted'] ?? false) === true
            : $isAutomatedAccount
                && ($unit['scripted'] ?? false) === true
                && ($unit['hypothetical'] ?? false) !== true
                && $this->isPlayerTeam($writerTeam)
                && (string) ($unit['team'] ?? '') === $this->teamValue($writerTeam);

        unset($unit['scripted']);
        if ($isScripted) {
            $unit['scripted'] = true;
        } else {
            unset($unit['contactScript']);
        }

        return $unit;
    }

    private function teamValue(TeamEnum|string|null $team): string
    {
        if ($team instanceof TeamEnum) {
            return $team->value;
        }
        return (string) $team;
    }
}
