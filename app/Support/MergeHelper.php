<?php
declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\Log as AppLog;

/**
 * Helper class for handling entity merge operations
 *
 * Reduces code duplication between author and publisher merge endpoints
 */
class MergeHelper
{
    /**
     * Process a merge request for authors or publishers and return a JSON HTTP response.
     *
     * Parses and validates the request payload, performs the merge using the appropriate repository,
     * optionally updates the merged primary entity's name, and returns a JSON response describing
     * success or failure.
     *
     * @param string $entityType 'autori' for authors or 'editori' for publishers; selects repository and localized messages.
     * @return Response HTTP response whose JSON body contains the outcome. Uses status 200 for successful merges (and merge_error responses), 400 for validation/JSON errors, and 500 for unexpected server errors.
     */
    public static function handleMergeRequest(
        Request $request,
        Response $response,
        \mysqli $db,
        string $entityType
    ): Response {
        // Parse request body
        $data = $request->getParsedBody();
        if (!$data) {
            $rawBody = (string) $request->getBody();
            if ($rawBody !== '') {
                $data = json_decode($rawBody, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => __('Formato JSON non valido')
                    ]));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
            } else {
                $data = [];
            }
        }

        // Only positive integer ids count: `[12, 0]` is one author, not two,
        // and must be answered with "select at least two" rather than reach
        // the repository. A payload of the wrong shape is a validation error,
        // never a TypeError outside the try below.
        $data = is_array($data) ? $data : [];
        $rawIds = is_array($data['ids'] ?? null) ? $data['ids'] : [];
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $rawIds),
            static fn (int $id): bool => $id > 0
        )));
        // primary_id: absent, null or '' (an untouched form field) mean "no
        // choice", and only then does the repository pick the survivor. Any
        // other value must be a positive integer (an int, or a string of
        // digits) that is in the selection: an array, a fraction, "13abc" or
        // a boolean used to collapse to null or to another id, and the merge
        // went ahead with a survivor nobody chose, deleting the others for
        // good. Such a value is refused below, before any write.
        $rawPrimary = $data['primary_id'] ?? null;
        $primaryGiven = $rawPrimary !== null && $rawPrimary !== '';
        $requestedPrimaryId = null;
        if (is_int($rawPrimary) && $rawPrimary > 0) {
            $requestedPrimaryId = $rawPrimary;
        } elseif (is_string($rawPrimary) && preg_match('/^\s*[1-9][0-9]*\s*$/', $rawPrimary) === 1) {
            $requestedPrimaryId = (int) trim($rawPrimary);
        }
        $newName = is_string($data['new_name'] ?? null) ? trim($data['new_name']) : '';

        // Get entity-specific labels
        $labels = self::getLabels($entityType);

        // Validate minimum IDs
        if (count($ids) < 2) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => $labels['min_error']
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Validate primary_id: given, it must be a usable id in the ids array
        if ($primaryGiven && ($requestedPrimaryId === null || !in_array($requestedPrimaryId, $ids, true))) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => $labels['primary_error']
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        try {
            // Get the appropriate repository
            $repo = self::getRepository($db, $entityType);
            $mergeMethod = $entityType === 'autori' ? 'mergeAuthors' : 'mergePublishers';
            $primaryId = $repo->$mergeMethod($ids, $requestedPrimaryId);

            if ($primaryId) {
                // Log successful merge
                AppLog::info("merge.{$entityType}.success", [
                    'primary_id' => $primaryId,
                    'merged_ids' => array_values(array_filter($ids, fn($id) => $id !== $primaryId)),
                    'entity_type' => $entityType
                ]);

                // Rename if requested
                if ($newName !== '') {
                    $current = $repo->getById($primaryId);
                    if ($current !== null) {
                        $repo->update($primaryId, array_merge($current, ['nome' => $newName]));
                    }
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => $labels['success'],
                    'primary_id' => $primaryId
                ]));
            } else {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => $labels['merge_error']
                ]));
            }
        } catch (\Throwable $e) {
            AppLog::error("merge.{$entityType}.error", [
                'error' => $e->getMessage(),
                'entity_type' => $entityType,
            ]);
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => $labels['unexpected_error']
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Get the appropriate repository for the entity type
     */
    private static function getRepository(\mysqli $db, string $entityType): object
    {
        return match ($entityType) {
            'autori' => new \App\Models\AuthorRepository($db),
            'editori' => new \App\Models\PublisherRepository($db),
            default => throw new \InvalidArgumentException("Unknown entity type: $entityType")
        };
    }

    /**
     * Get localized labels for the entity type
     */
    private static function getLabels(string $entityType): array
    {
        return match ($entityType) {
            'autori' => [
                'min_error' => __('Seleziona almeno 2 autori da unire'),
                'primary_error' => __('L\'ID primario deve essere presente nella lista degli autori da unire'),
                'success' => __('Autori uniti con successo'),
                'merge_error' => __('Errore durante l\'unione degli autori'),
                'unexpected_error' => __('Errore imprevisto durante l\'unione degli autori'),
                'log_prefix' => 'Author'
            ],
            'editori' => [
                'min_error' => __('Seleziona almeno 2 editori da unire'),
                'primary_error' => __('L\'ID primario deve essere presente nella lista degli editori da unire'),
                'success' => __('Editori uniti con successo'),
                'merge_error' => __('Errore durante l\'unione degli editori'),
                'unexpected_error' => __('Errore imprevisto durante l\'unione degli editori'),
                'log_prefix' => 'Publisher'
            ],
            default => throw new \InvalidArgumentException("Unknown entity type: $entityType")
        };
    }
}
