<?php

declare(strict_types=1);

namespace PhrameCms\Proposal\Security;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Security\ActorType;

/**
 * Dry-run-only ActorInterface decorator used strictly during `proposal.create` simulation.
 *
 * Keeps all of the wrapped actor's existing scopes and promotes any `propose.<perm>` scope
 * to `<perm>` so `OperationBus` and dynamic per-resource guards can validate inputs and
 * compute canonical diffs without granting live write permissions.
 *
 * CRITICAL SECURITY INVARIANT:
 * - Instances of this class MUST ONLY ever be passed to `OperationBus` with `dryRun: true`.
 * - It MUST NEVER be used for live execution (`dryRun: false`).
 * - It MUST NEVER grant `*` unless the wrapped actor explicitly held `propose.*` (or `*`).
 */
final readonly class ProposalPreviewActor implements ActorInterface
{
    public const string PROPOSE_PREFIX = 'propose.';

    /** @var list<string> */
    private array $derivedScopes;

    public function __construct(
        private ActorInterface $inner,
    ) {
        $prefixLength = strlen(self::PROPOSE_PREFIX);
        $derived = [];

        foreach ($inner->scopes() as $scope) {
            $derived[] = $scope;

            if (!str_starts_with($scope, self::PROPOSE_PREFIX)) {
                continue;
            }

            $promoted = substr($scope, $prefixLength);

            if ($promoted === '' || preg_match('/\s/', $promoted) === 1) {
                continue;
            }

            $derived[] = $promoted;
        }

        $this->derivedScopes = array_values(array_unique($derived));
    }

    public static function hasProposeScopes(ActorInterface $actor): bool
    {
        foreach ($actor->scopes() as $scope) {
            if (str_starts_with($scope, self::PROPOSE_PREFIX)) {
                return true;
            }
        }

        return false;
    }

    public function id(): string
    {
        return $this->inner->id();
    }

    public function type(): ActorType
    {
        return $this->inner->type();
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return $this->derivedScopes;
    }

    public function onBehalfOf(): ?string
    {
        return $this->inner->onBehalfOf();
    }

    public function sessionId(): ?string
    {
        return $this->inner->sessionId();
    }
}
