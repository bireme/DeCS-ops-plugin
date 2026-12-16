<?php

namespace APP\plugins\generic\decsKeywords;

use APP\core\Application;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\Cache;
use PKP\components\forms\FormComponent;
use PKP\components\forms\publication\Details;
use PKP\config\Config;
use PKP\controlledVocab\ControlledVocab;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;

/**
 * Generic plugin that restricts the submission keywords field to DeCS/MeSH
 * descriptors retrieved from the BIREME DeCS API.
 *
 * <p>The plugin replaces the keywords field component in the publication
 * Details and Metadata forms, answers the vocabulary suggestion API with
 * DeCS descriptors and loads the browser component that renders them.</p>
 *
 * <p>Suggestions come from the DeCS quickterm service, which matches the
 * beginning of every typed word in preferred terms and synonyms. Each term
 * found is then resolved through its tree number to the preferred
 * descriptor and its NLM identifier.</p>
 */
class DecsKeywordsPlugin extends GenericPlugin
{
    private const QUICKTERM_URL = 'https://api.bvsalud.org/decs/v2/quickterm';
    private const TREE_URL = 'https://api.bvsalud.org/decs/v2/get-tree';
    private const MAX_SUGGESTIONS = 15;
    /** Minimum letters and digits typed before DeCS is queried. */
    private const MIN_QUERY_LENGTH = 3;
    /**
     * Terms requested from the quickterm prefix query. The service returns
     * them in alphabetical order of the whole term, so enough of them are
     * requested to rank them locally before choosing which ones to resolve.
     */
    private const QUICKTERM_COUNT = 500;
    /** Terms requested from the quickterm whole-word query, ordered by DeCS with exact terms first. */
    private const QUICKTERM_WORD_COUNT = 50;
    /** Maximum tree numbers resolved per suggestion request. */
    private const MAX_TREE_LOOKUPS = 25;
    /** HTTP statuses of a rejected API key, which are not logged. */
    private const UNLOGGED_STATUSES = [401, 403];
    private const CACHE_SECONDS = 86400;

    /**
     * Registers the plugin and, when it is enabled, its hooks.
     *
     * @param string $category the plugin category
     * @param string $path the plugin path
     * @param int|null $mainContextId the context ID, or null for the current context
     * @return bool true if the plugin was registered successfully
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
        if ($success && $this->getEnabled()) {
            Hook::add('Form::config::before', [$this, 'configureKeywords']);
            Hook::add('API::vocabs::external', [$this, 'suggestKeywords']);
            Hook::add('TemplateManager::display', [$this, 'loadJavaScript']);
        }
        return $success;
    }

    /**
     * Returns the plugin name shown in the plugin list.
     *
     * @return string the display name
     */
    public function getDisplayName(): string
    {
        return 'Palavras-chave DeCS';
    }

    /**
     * Returns the plugin description shown in the plugin list.
     *
     * @return string the description
     */
    public function getDescription(): string
    {
        return 'Busca descritores DeCS no campo Palavras-chave dos formulários Detalhes e Metadados.';
    }

    /**
     * Replaces the keywords field of the Details and Metadata forms with the
     * DeCS component and marks its suggestion requests for this plugin.
     *
     * <p>Other forms are left unchanged.</p>
     *
     * @param string $hookName the hook name, {@code Form::config::before}
     * @param FormComponent $form the form being configured
     * @return bool always false, so other hook callbacks still run
     */
    public function configureKeywords(string $hookName, FormComponent $form): bool
    {
        if (!($form instanceof Details)
            && !($form instanceof \PKP\components\forms\publication\PKPMetadataForm)) {
            return false;
        }
        $field = $form->getField('keywords');
        if ($field) {
            $field->component = 'field-decs-keywords';
            $field->getParams['decsKeywords'] = '1';
            if (!str_contains($field->apiUrl, 'decsKeywords=')) {
                $separator = str_contains($field->apiUrl, '?') ? '&' : '?';
                $field->apiUrl .= $separator . 'decsKeywords=1';
            }
            $field->description = 'Digite para buscar descritores DeCS/MeSH e selecione os termos desejados.';
        }
        return false;
    }

    /**
     * Adds the browser component script to backend pages.
     *
     * <p>The script is loaded late so that it runs after the OPS component
     * registry is available and before the forms are initialised.</p>
     *
     * @param string $hookName the hook name, {@code TemplateManager::display}
     * @param array $args the hook arguments; the first one is the TemplateManager
     * @return bool always false, so other hook callbacks still run
     */
    public function loadJavaScript(string $hookName, array $args): bool
    {
        $templateMgr = $args[0];
        $request = Application::get()->getRequest();
        $templateMgr->addJavaScript(
            'decs-keywords',
            $request->getBaseUrl() . '/' . $this->getPluginPath() . '/js/DecsKeywords.js?v=1.2.1.0',
            [
                'contexts' => 'backend',
                'priority' => TemplateManager::STYLE_SEQUENCE_LATE,
            ]
        );
        return false;
    }

    /**
     * Answers a keyword suggestion request from the DeCS field with DeCS
     * descriptors for the typed term.
     *
     * <p>Only keyword requests marked with {@code decsKeywords=1} are handled.
     * For them, previously stored free keywords are never returned, and texts
     * with fewer than {@link MIN_QUERY_LENGTH} letters and digits produce an
     * empty list without querying DeCS. Failures of the DeCS service produce
     * an empty list and are logged by {@link logError()}.</p>
     *
     * @param string $hookName the hook name, {@code API::vocabs::external}
     * @param mixed $vocab the controlled vocabulary symbolic name
     * @param mixed $term the text typed by the user
     * @param mixed $locale the locale of the field
     * @param array $data the suggestions returned to the browser; replaced by this method
     * @param mixed $entries the vocabulary entries found by OPS; not used
     * @param mixed $illuminateRequest the HTTP request, used to read the {@code decsKeywords} flag
     * @param mixed $responseFactory the response factory supplied by the hook; not used
     * @param mixed $request the PKP request supplied by the hook; not used
     * @return bool always false, so OPS builds the response from {@code $data}
     */
    public function suggestKeywords(
        string $hookName,
        $vocab,
        $term,
        $locale,
        &$data,
        &$entries,
        $illuminateRequest,
        $responseFactory,
        $request
    ): bool {
        if ($vocab !== ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_KEYWORD
            || $illuminateRequest->query('decsKeywords') !== '1') {
            return false;
        }

        // Never mix previously entered free keywords with DeCS suggestions.
        $data = [];
        $query = is_string($term) ? trim($term) : '';
        if (preg_match_all('/[\p{L}\p{N}]/u', $query) < self::MIN_QUERY_LENGTH || strlen($query) > 500) {
            return false;
        }

        $language = strtolower(substr(str_replace('-', '_', (string) $locale), 0, 2));
        if (!in_array($language, ['pt', 'es', 'en', 'fr'], true)) {
            return false;
        }

        $apiKey = trim((string) Config::getVar('decs', 'api_key'));
        if ($apiKey === '') {
            error_log('[decsKeywords] Configure [decs] api_key em config.inc.php.');
            return false;
        }

        $search = $this->buildQuickTermQuery($query);
        if ($search === '') {
            return false;
        }

        try {
            // The whole-word query finds exact terms that a broad prefix query
            // may cut off, such as Saúde for "saude"; both run in parallel.
            $payloads = $this->fetchMany(self::QUICKTERM_URL, [
                'word' => [
                    'query' => rtrim($search, '$'),
                    'lang' => $language,
                    'count' => self::QUICKTERM_WORD_COUNT,
                    'format' => 'json',
                ],
                'prefix' => [
                    'query' => $search,
                    'lang' => $language,
                    'count' => self::QUICKTERM_COUNT,
                    'format' => 'json',
                ],
            ], $apiKey);
            $termRanks = $this->parseTreeIds(array_values($payloads), $query);
            $suggestions = $this->resolveTreeIds(array_keys($termRanks), $language, $apiKey);
            $data = $this->limitSuggestions($suggestions, $query, $termRanks);
        } catch (\Throwable $error) {
            $this->logError($error);
        }
        return false;
    }

    /**
     * Logs a failure of a DeCS query, tagged {@code [decsKeywords]}.
     *
     * <p>Only the error message is logged, never the API key, request URL or
     * response body. Rejections of the API key (HTTP 401 and 403) are not
     * logged.</p>
     *
     * @param \Throwable $error the failure
     */
    private function logError(\Throwable $error): void
    {
        if ($error instanceof \RuntimeException && in_array($error->getCode(), self::UNLOGGED_STATUSES, true)) {
            return;
        }
        error_log('[decsKeywords] ' . $error->getMessage());
    }

    /**
     * Converts the typed text into a quickterm prefix query.
     *
     * <p>The quickterm service matches prefixes only in lower case, without
     * accents and with words separated by spaces, so the text is converted
     * accordingly and {@code $} is appended to match the beginning of the
     * last word. For example, {@code Febre Amar} becomes {@code febre amar$}
     * and {@code COVID-19} becomes {@code covid 19$}.</p>
     *
     * @param string $query the text typed by the user
     * @return string the quickterm query, or an empty string if no letter or digit remains
     */
    public function buildQuickTermQuery(string $query): string
    {
        $words = $this->searchWords($query);
        return $words ? implode(' ', $words) . '$' : '';
    }

    /**
     * Removes diacritics from a text, such as {@code ã} becoming {@code a}.
     *
     * <p>Uses Unicode decomposition when the intl extension is available,
     * falling back to iconv transliteration.</p>
     *
     * @param string $text the text to convert
     * @return string the text without diacritics
     */
    private function removeAccents(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
            if ($decomposed !== false) {
                return (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }
        $ascii = function_exists('iconv') ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) : false;
        return $ascii === false ? $text : $ascii;
    }

    /**
     * Extracts the tree numbers of the most relevant terms found by quickterm.
     *
     * <p>The terms of all responses are ordered by {@link relevance()} to the
     * typed text, so that {@code home} resolves Homem and Homens before the
     * many terms with a later word starting with {@code home}. Synonyms share
     * the tree number of their descriptor, so the result keeps the first
     * occurrence of each tree number, up to {@link MAX_TREE_LOOKUPS}
     * entries.</p>
     *
     * @param array[] $payloads the decoded quickterm responses, in priority order
     * @param string $query the text typed by the user
     * @return array<string, int> the rank of the best term of each distinct tree
     *         number, by tree number, most relevant first
     */
    public function parseTreeIds(array $payloads, string $query): array
    {
        $typedWords = $this->searchWords($query);
        $terms = [];
        foreach ($payloads as $payload) {
            foreach ($payload['objects'] ?? [] as $object) {
                $treeId = trim((string) ($object['item']['attr']['id'] ?? ''));
                if ($treeId !== '') {
                    $term = (string) ($object['item']['attr']['term'] ?? '');
                    $terms[] = [$this->relevance($term, $typedWords), count($terms), $treeId];
                }
            }
        }
        // Rank, then term length, then original position: a stable relevance order.
        sort($terms);

        $ranks = [];
        foreach ($terms as [$relevance, , $treeId]) {
            if (!isset($ranks[$treeId])) {
                $ranks[$treeId] = $relevance[0];
                if (count($ranks) >= self::MAX_TREE_LOOKUPS) {
                    break;
                }
            }
        }
        return $ranks;
    }

    /**
     * Rates how well a term matches the typed text; lower is better.
     *
     * <p>The result is {@code [rank, length]}, compared in that order. Ranks:
     * 0, the term equals the text; 1, the term starts with the text, such as
     * Homens for {@code home}; 2, every typed word starts some word of the
     * term, such as Saúde do Homem; 3, any other term, found by DeCS through
     * a variant spelling. The length, in words without accents, puts shorter
     * and therefore more general terms first within a rank.</p>
     *
     * @param string $term the term or descriptor name
     * @param string[] $typedWords the typed words, as returned by {@link searchWords()}
     * @return int[] the rank and the length of the term
     */
    private function relevance(string $term, array $typedWords): array
    {
        $words = $this->searchWords($term);
        $text = implode(' ', $words);
        $typed = implode(' ', $typedWords);
        $length = mb_strlen($text, 'UTF-8');
        if ($text === $typed) {
            return [0, $length];
        }
        if ($typed !== '' && str_starts_with($text, $typed)) {
            return [1, $length];
        }
        return [$this->matchesPrefixes($words, $typedWords) ? 2 : 3, $length];
    }

    /**
     * Resolves tree numbers to the preferred descriptors in a language.
     *
     * <p>Cached descriptors are reused; the others are requested from the
     * get-tree service in parallel and cached for {@link CACHE_SECONDS}
     * seconds. Tree numbers that cannot be resolved are skipped. A
     * descriptor with several tree numbers appears only once.</p>
     *
     * @param string[] $treeIds the tree numbers, in display order
     * @param string $language the two-letter language code: pt, es, en or fr
     * @param string $apiKey the DeCS API key
     * @return array the suggestions in the order of the tree numbers, keyed by the
     *         first tree number of each descriptor, each with {@code name},
     *         {@code source} and, when available, {@code identifier}
     */
    public function resolveTreeIds(array $treeIds, string $language, string $apiKey): array
    {
        $descriptors = [];
        $missing = [];
        foreach ($treeIds as $treeId) {
            $cached = $this->cacheGet($this->cacheKey($language, $treeId));
            if (is_array($cached)) {
                $descriptors[$treeId] = $cached;
            } else {
                $missing[$treeId] = ['tree_id' => $treeId, 'lang' => $language, 'format' => 'json'];
            }
        }
        foreach ($this->fetchMany(self::TREE_URL, $missing, $apiKey) as $treeId => $payload) {
            $descriptor = $this->parseSuggestions($payload, $language)[0] ?? null;
            if ($descriptor !== null) {
                $descriptors[$treeId] = $descriptor;
                $this->cachePut($this->cacheKey($language, $treeId), $descriptor);
            }
        }

        $suggestions = [];
        $seen = [];
        foreach ($treeIds as $treeId) {
            $descriptor = $descriptors[$treeId] ?? null;
            if ($descriptor === null) {
                continue;
            }
            $key = $descriptor['identifier'] ?? $descriptor['name'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $suggestions[$treeId] = $descriptor;
            }
        }
        return $suggestions;
    }

    /**
     * Builds the cache key of a descriptor resolved from a tree number.
     *
     * @param string $language the two-letter language code
     * @param string $treeId the tree number
     * @return string the cache key
     */
    private function cacheKey(string $language, string $treeId): string
    {
        return 'decsKeywords.tree.' . $language . '.' . $treeId;
    }

    /**
     * Reads a value from the OPS cache.
     *
     * @param string $key the cache key
     * @return mixed the cached value, or null if it is missing or the cache is unavailable
     */
    private function cacheGet(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $error) {
            return null;
        }
    }

    /**
     * Stores a value in the OPS cache for {@link CACHE_SECONDS} seconds.
     *
     * <p>Failures are ignored: the value is simply requested again later.</p>
     *
     * @param string $key the cache key
     * @param array $value the value to store
     */
    private function cachePut(string $key, array $value): void
    {
        try {
            Cache::put($key, $value, self::CACHE_SECONDS);
        } catch (\Throwable $error) {
            // Caching is an optimisation only.
        }
    }

    /**
     * Queries a DeCS service several times in parallel.
     *
     * <p>A failed query is logged and left out of the result; the others are
     * still returned.</p>
     *
     * @param string $url the service URL, without query string
     * @param array $paramsByKey the query string parameters of each query, by result key
     * @param string $apiKey the DeCS API key
     * @return array the decoded JSON responses of the successful queries, by result key
     * @throws \RuntimeException if cURL is unavailable
     */
    private function fetchMany(string $url, array $paramsByKey, string $apiKey): array
    {
        if (!$paramsByKey) {
            return [];
        }
        $multi = curl_multi_init();
        $handles = [];
        foreach ($paramsByKey as $key => $params) {
            $handles[$key] = $this->openHandle($url, $params, $apiKey);
            curl_multi_add_handle($multi, $handles[$key]);
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running && curl_multi_select($multi, 1.0) === -1) {
                usleep(10000);
            }
        } while ($running && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $key => $handle) {
            try {
                $results[$key] = $this->decodeResponse($handle, (string) curl_multi_getcontent($handle));
            } catch (\Throwable $error) {
                $this->logError($error);
            }
            curl_multi_remove_handle($multi, $handle);
        }
        // PHP 8.5 closes cURL handles when their last references are released.
        unset($handles, $handle, $multi);
        return $results;
    }

    /**
     * Creates a configured cURL handle for a DeCS service request.
     *
     * @param string $url the service URL, without query string
     * @param array $params the query string parameters
     * @param string $apiKey the DeCS API key, sent in the {@code apikey} header
     * @return \CurlHandle the handle, ready to be executed
     * @throws \RuntimeException if cURL is unavailable or the handle cannot be created
     */
    private function openHandle(string $url, array $params, string $apiKey): \CurlHandle
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Extensão PHP cURL indisponível.');
        }
        $handle = curl_init($url . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
        if ($handle === false) {
            throw new \RuntimeException('Não foi possível iniciar a consulta DeCS.');
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'apikey: ' . $apiKey],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        return $handle;
    }

    /**
     * Validates and decodes the response of an executed cURL handle.
     *
     * @param \CurlHandle $handle the executed handle
     * @param string $body the response body
     * @return array the decoded JSON response, containing an {@code objects} array
     * @throws \RuntimeException if the connection failed, the service did not
     *         return HTTP 200 or the response has an unexpected format
     * @throws \JsonException if the response body is not valid JSON
     */
    private function decodeResponse(\CurlHandle $handle, string $body): array
    {
        if (curl_errno($handle) !== 0) {
            throw new \RuntimeException('Falha de conexão DeCS; código cURL ' . curl_errno($handle) . '.');
        }
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        if ($status !== 200) {
            throw new \RuntimeException('Consulta DeCS retornou HTTP ' . $status . '.', $status);
        }
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !isset($payload['objects']) || !is_array($payload['objects'])) {
            throw new \RuntimeException('Resposta DeCS em formato inesperado.');
        }
        return $payload;
    }

    /**
     * Orders the suggestions by relevance and limits them to
     * {@link MAX_SUGGESTIONS} entries.
     *
     * <p>Descriptors are ordered by the {@link relevance()} of their own
     * name: the one named as the query comes first, so the limit never drops
     * the term that Enter selects in the browser, then names starting with
     * the query, shortest first, then names with a word starting with each
     * typed word. A descriptor with a synonym equal to the query, such as
     * Neoplasias for {@code cancer}, counts as named as the query. Other
     * descriptors found only through a synonym come last, in the order of
     * their synonyms' relevance.</p>
     *
     * @param array $suggestions the suggestions built by {@link resolveTreeIds()},
     *        keyed by tree number
     * @param string $query the text typed by the user
     * @param array<string, int> $termRanks the rank of the best term found for each
     *        tree number, as returned by {@link parseTreeIds()}
     * @return array at most {@link MAX_SUGGESTIONS} suggestions
     */
    public function limitSuggestions(array $suggestions, string $query, array $termRanks = []): array
    {
        $typedWords = $this->searchWords($query);
        $ranked = [];
        $position = 0;
        foreach ($suggestions as $treeId => $suggestion) {
            $relevance = $this->relevance($suggestion['name'], $typedWords);
            if ($relevance[0] !== 0 && ($termRanks[$treeId] ?? null) === 0) {
                // After the descriptor named as the query, which Enter selects.
                $relevance = [0, PHP_INT_MAX];
            } elseif ($relevance[0] === 3) {
                // Synonym matches keep the order of the synonyms that found them.
                $relevance[1] = 0;
            }
            $ranked[] = [$relevance, $position++, $suggestion];
        }
        usort($ranked, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_slice(array_column($ranked, 2), 0, self::MAX_SUGGESTIONS);
    }

    /**
     * Splits a text into lower-case words without accents, as quickterm compares them.
     *
     * @param string $text the text to split
     * @return string[] the words, possibly empty
     */
    private function searchWords(string $text): array
    {
        $text = $this->removeAccents(mb_strtolower($text, 'UTF-8'));
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Tells whether every typed word is the beginning of some word of a name.
     *
     * @param string[] $nameWords the words of the descriptor name
     * @param string[] $typedWords the words typed by the user
     * @return bool true if all typed words match, or if no word was typed
     */
    private function matchesPrefixes(array $nameWords, array $typedWords): bool
    {
        foreach ($typedWords as $typed) {
            $found = false;
            foreach ($nameWords as $word) {
                if (str_starts_with($word, $typed)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }
        return true;
    }

    /**
     * Converts a DeCS get-tree response into keyword suggestions.
     *
     * <p>Each record yields one suggestion with the descriptor in the
     * requested language. Records without a descriptor in that language and
     * duplicate names are skipped. The identifier is the NLM unique
     * identifier or, when missing, {@code decs:} followed by the DeCS MFN.</p>
     *
     * @param array $payload the decoded DeCS response
     * @param string $language the two-letter language code: pt, es, en or fr
     * @return array the suggestions, each with {@code name}, {@code source}
     *         and, when available, {@code identifier}
     */
    public function parseSuggestions(array $payload, string $language): array
    {
        $preferredLocales = match ($language) {
            'pt' => ['pt-br', 'pt'],
            'es' => ['es', 'es-es'],
            'en' => ['en'],
            'fr' => ['fr'],
            default => [],
        };
        $suggestions = [];
        $seen = [];
        foreach ($payload['objects'] ?? [] as $object) {
            $records = $object['decsws_response']['record_list']['record'] ?? [];
            if (isset($records['descriptor_list']) || isset($records['descriptor'])) {
                $records = [$records];
            }
            foreach ($records as $record) {
                $name = '';
                foreach ($preferredLocales as $preferredLocale) {
                    foreach ($record['descriptor_list'] ?? [] as $descriptor) {
                        if (strtolower((string) ($descriptor['attr']['lang'] ?? '')) === $preferredLocale) {
                            $name = trim((string) ($descriptor['descriptor'] ?? ''));
                            if ($name !== '') {
                                break 2;
                            }
                        }
                    }
                }
                if ($name === '' || isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $suggestion = ['name' => $name, 'source' => 'DeCS'];
                $identifier = trim((string) ($record['unique_identifier_nlm'] ?? ''));
                if ($identifier === '' && isset($record['attr']['mfn'])) {
                    $identifier = 'decs:' . $record['attr']['mfn'];
                }
                if ($identifier !== '') {
                    $suggestion['identifier'] = $identifier;
                }
                $suggestions[] = $suggestion;
            }
        }
        return $suggestions;
    }
}
