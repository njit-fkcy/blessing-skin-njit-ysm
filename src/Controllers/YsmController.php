<?php

namespace NjitYsm\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * YSM 模型库控制器：独立模型库浏览 + 登录用户上传/管理自己的模型 + 我的衣柜中的模型与目标服务器选择。
 * 数据与文件全部由本机通用中控 njit-hub（http://127.0.0.1:18290）维护，本插件只做页面与代理。
 */
class YsmController extends Controller
{
    private const MAX_UPLOAD_BYTES = 104857600; // 100MB，与中控一致

    // ---------- 与中控 njit-hub 通信 ----------

    private function hubConfig(): array
    {
        $path = base_path('plugins/njit-ysm/secrets.json');
        $data = json_decode((string) @file_get_contents($path), true);
        if (!is_array($data)) {
            $data = [];
        }

        return [
            'url' => rtrim((string) ($data['hub_admin_url'] ?? 'http://127.0.0.1:18290'), '/'),
            'token' => (string) ($data['hub_admin_token'] ?? ''),
            'public_base' => rtrim((string) ($data['hub_public_base'] ?? 'https://www.njit-fkcy.top/njit-hub'), '/'),
        ];
    }

    private function hub(string $method, string $path, $body = null, array $extraHeaders = []): array
    {
        $cfg = $this->hubConfig();
        $ch = curl_init($cfg['url'] . $path);
        $headers = array_merge(['X-Hub-Admin: ' . $cfg['token'], 'Accept: application/json'], $extraHeaders);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 200,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            return ['status' => 0, 'json' => null, 'error' => $err];
        }

        return ['status' => $code, 'json' => json_decode($raw, true), 'error' => ''];
    }

    private function hubJson(string $method, string $path, array $data = []): array
    {
        return $this->hub($method, $path, json_encode($data, JSON_UNESCAPED_UNICODE), ['Content-Type: application/json']);
    }

    private function allModels(): array
    {
        $r = $this->hub('GET', '/admin/ysm/models');

        return ($r['status'] === 200 && is_array($r['json']['models'] ?? null)) ? $r['json']['models'] : [];
    }

    private function findModel(string $id): ?array
    {
        foreach ($this->allModels() as $m) {
            if (($m['id'] ?? '') === $id) {
                return $m;
            }
        }

        return null;
    }

    private function servers(string $modelId = null): array
    {
        $path = '/admin/ysm/servers' . ($modelId ? ('?model_id=' . rawurlencode($modelId)) : '');
        $r = $this->hub('GET', $path);

        return ($r['status'] === 200 && is_array($r['json']['servers'] ?? null)) ? $r['json']['servers'] : [];
    }

    private function decorate(array $m): array
    {
        $cfg = $this->hubConfig();
        $previews = [];
        foreach ((array) ($m['previews'] ?? []) as $p) {
            if (is_string($p) && $p !== '') {
                $previews[] = $cfg['public_base'] . $p;
            }
        }
        if (empty($previews)) {
            $single = (string) ($m['preview'] ?? '');
            if ($single !== '' && $single[0] === '/') {
                $previews[] = $cfg['public_base'] . $single;
            }
        }
        $m['preview_urls'] = $previews;
        $m['preview_url'] = $previews[0] ?? '';
        $m['size_human'] = self::humanSize((int) ($m['size'] ?? 0));

        return $m;
    }

    private static function humanSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 0) . ' KB';
        }

        return $bytes . ' B';
    }

    // ---------- 账号与玩家名 ----------

    private function accountId(): string
    {
        return 'bs:' . (int) Auth::user()->uid;
    }

    private function defaultPlayers(): array
    {
        try {
            return DB::table('players')
                ->where('uid', Auth::user()->uid)
                ->pluck('name')
                ->filter(fn ($n) => is_string($n) && preg_match('/^[A-Za-z0-9_]{1,16}$/', $n))
                ->values()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function parsePlayers($raw): array
    {
        $out = [];
        $bad = [];
        foreach (preg_split('/[\s,，]+/u', (string) $raw) as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9_]{1,16}$/', $p)) {
                $bad[] = $p;
                continue;
            }
            $k = strtolower($p);
            if (!isset($out[$k])) {
                $out[$k] = $p;
            }
        }

        return ['players' => array_values($out), 'bad' => $bad];
    }

    private function selections(string $account): array
    {
        $r = $this->hub('GET', '/admin/ysm/selection?account=' . rawurlencode($account));

        return ($r['status'] === 200 && is_array($r['json']['selections'] ?? null)) ? $r['json']['selections'] : [];
    }

    private function closetIds(string $account): array
    {
        $r = $this->hub('GET', '/admin/ysm/closet?account=' . rawurlencode($account));

        return ($r['status'] === 200 && is_array($r['json']['models'] ?? null)) ? array_values($r['json']['models']) : [];
    }

    // ---------- 独立模型库 ----------

    private const PER_PAGE = 12;
    private const SORTS = ['relevance' => '相关度', 'newest' => '最新上传', 'popular' => '选用最多'];
    private const TAG_GROUPS = ['风格', '角色', '服装', '题材', '道具', '配色'];

    public function index(Request $request)
    {
        $data = $this->buildListing($request);
        $data['results_html'] = view('NjitYsm::_results', $data)->render();
        $data['hot_tags'] = $this->hotTagLinks($data);
        $data['tag_groups'] = $this->tagGroupLinks($data);
        $data['msg'] = session()->pull('ysm_message');
        $data['err'] = session()->pull('ysm_error');

        return view('NjitYsm::models', $data);
    }

    public function results(Request $request)
    {
        $data = $this->buildListing($request);

        return response()->json([
            'ok' => true,
            'html' => view('NjitYsm::_results', $data)->render(),
            'q' => $data['q'],
            'tags' => $data['tags'],
            'sort' => $data['sort'],
            'page' => $data['page'],
            'pages' => $data['pages'],
            'total' => $data['total'],
            'is_search' => $data['is_search'],
            'summary' => $data['summary'],
        ]);
    }

    public function suggest(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $q = mb_substr($q, 0, 32);
        if ($q === '') {
            return response()->json(['ok' => true, 'q' => '', 'models' => [], 'tags' => [], 'terms' => []]);
        }
        $r = $this->hub('GET', '/admin/ysm/suggest?' . http_build_query(['q' => $q, 'limit' => 6]));
        $data = ($r['status'] === 200 && is_array($r['json'])) ? $r['json'] : [];
        $models = [];
        foreach (array_slice((array) ($data['models'] ?? []), 0, 6) as $m) {
            $id = (string) ($m['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $models[] = ['id' => $id, 'name' => (string) ($m['name'] ?? ''), 'url' => url('models/' . $id)];
        }
        $tags = [];
        foreach (array_slice((array) ($data['tags'] ?? []), 0, 6) as $t) {
            $tg = (string) ($t['tag'] ?? '');
            if ($tg !== '') {
                $tags[] = ['tag' => $tg, 'count' => (int) ($t['count'] ?? 0)];
            }
        }
        $terms = [];
        foreach (array_slice((array) ($data['terms'] ?? []), 0, 8) as $term) {
            if (is_string($term) && $term !== '') {
                $terms[] = $term;
            }
        }

        return response()->json(['ok' => true, 'q' => $q, 'models' => $models, 'tags' => $tags, 'terms' => $terms]);
    }

    private function listingState(Request $request): array
    {
        $q = trim((string) $request->query('q', ''));
        $q = mb_substr($q, 0, 64);
        $tags = [];
        $raw = $request->query('tag', '');
        $rawMore = (string) $request->query('tags', '');
        $candidates = array_merge((array) $raw, explode(',', $rawMore));
        foreach ($candidates as $t) {
            $t = trim((string) $t);
            if ($t !== '' && !in_array($t, $tags, true)) {
                $tags[] = mb_substr($t, 0, 40);
            }
            if (count($tags) >= 6) {
                break;
            }
        }
        $sort = (string) $request->query('sort', '');
        if (!isset(self::SORTS[$sort])) {
            $sort = $q !== '' ? 'relevance' : 'newest';
        }
        if ($q === '' && $sort === 'relevance') {
            $sort = 'newest';
        }
        $page = (int) $request->query('page', 1);
        if ($page < 1) {
            $page = 1;
        }
        if ($page > 999) {
            $page = 999;
        }

        return ['q' => $q, 'tags' => $tags, 'sort' => $sort, 'page' => $page];
    }

    private function buildListing(Request $request): array
    {
        $loggedIn = Auth::check();
        $inCloset = $loggedIn ? array_flip($this->closetIds($this->accountId())) : [];
        $state = $this->listingState($request);
        $q = $state['q'];
        $tags = $state['tags'];
        $sort = $state['sort'];
        $page = $state['page'];
        $perPage = self::PER_PAGE;
        $isSearch = $q !== '' || !empty($tags);
        $total = 0;
        $items = [];
        if ($isSearch) {
            // 宫殿化检索：P1 简介 / P0.5 触发词与标签 / P2 仅给预览与下载指针
            $res = $this->searchModelsPage($q, $tags, $sort, $page, $perPage);
            $total = (int) ($res['total'] ?? 0);
            $items = (array) ($res['results'] ?? []);
            $pages = max(1, (int) ceil($total / $perPage));
            if ($items === [] && $total > 0 && $page > $pages) {
                $page = $pages;
                $res = $this->searchModelsPage($q, $tags, $sort, $page, $perPage);
                $items = (array) ($res['results'] ?? []);
            }
        } else {
            foreach ($this->allModels() as $m) {
                if (($m['status'] ?? '') === 'active' && ($m['visibility'] ?? '') === 'public') {
                    $items[] = $m;
                }
            }
            if ($sort === 'popular') {
                usort($items, function ($a, $b) {
                    $c = ((int) ($b['selectCount'] ?? 0)) <=> ((int) ($a['selectCount'] ?? 0));

                    return $c !== 0 ? $c : strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? ''));
                });
            } else {
                $sort = 'newest';
                usort($items, function ($a, $b) {
                    return strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? ''))
                        ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
                });
            }
            $total = count($items);
            $pages = max(1, (int) ceil($total / $perPage));
            if ($page > $pages) {
                $page = $pages;
            }
            $items = array_slice($items, ($page - 1) * $perPage, $perPage);
        }
        $models = [];
        foreach ($items as $item) {
            $d = $this->decorate($item);
            $d['in_closet'] = isset($inCloset[$d['id'] ?? '']);
            $d['name_html'] = '';
            $d['summary_html'] = '';
            $d['cue_items'] = [];
            if ($isSearch && $q !== '') {
                $d['name_html'] = $this->highlight((string) ($d['name'] ?? ''), $q);
                $d['summary_html'] = $this->highlight((string) ($d['summary'] ?? ''), $q);
                $cues = [];
                foreach ((array) ($d['cues'] ?? []) as $c) {
                    $c = (string) $c;
                    $cues[] = ['html' => $this->highlight($c, $q)];
                }
                $d['cue_items'] = array_slice($cues, 0, 6);
            }
            $models[] = $d;
        }
        $base = url('models');
        $bits = [];
        if ($q !== '') {
            $bits[] = '关键词「' . $q . '」';
        }
        if (!empty($tags)) {
            $bits[] = '标签「' . implode(' + ', $tags) . '」';
        }
        $summary = ($bits ? implode(' ', $bits) . ' · ' : '') . '共 ' . $total . ' 个模型 · 第 ' . $page . ' / ' . $pages . ' 页'
            . ' · 按' . self::SORTS[$sort];
        $pageLinks = [];
        if ($pages > 1) {
            $from = max(1, $page - 2);
            $to = min($pages, $page + 2);
            for ($i = $from; $i <= $to; $i++) {
                $pageLinks[] = [
                    'page' => $i,
                    'current' => $i === $page,
                    'url' => $this->listingUrl($base, $q, $tags, $sort, $i),
                ];
            }
        }
        $sortOptions = [];
        $sortOrder = $q !== '' ? ['relevance', 'newest', 'popular'] : ['newest', 'popular'];
        foreach ($sortOrder as $key) {
            $sortOptions[] = ['key' => $key, 'label' => self::SORTS[$key], 'current' => $key === $sort];
        }

        return [
            'models' => $models,
            'logged_in' => $loggedIn,
            'q' => $q,
            'tags' => $tags,
            'tag' => $tags[0] ?? '',
            'sort' => $sort,
            'sort_options' => $sortOptions,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'per_page' => $perPage,
            'is_search' => $isSearch,
            'summary' => $summary,
            'base_url' => $base,
            'clear_url' => $base,
            'prev_url' => $page > 1 ? $this->listingUrl($base, $q, $tags, $sort, $page - 1) : '',
            'next_url' => $page < $pages ? $this->listingUrl($base, $q, $tags, $sort, $page + 1) : '',
            'page_links' => $pageLinks,
        ];
    }

    private function listingUrl(string $base, string $q, array $tags, string $sort, int $page = 1, ?array $overrideTags = null, ?string $overrideSort = null): string
    {
        $useTags = $overrideTags === null ? $tags : $overrideTags;
        $useSort = $overrideSort === null ? $sort : $overrideSort;
        $params = [];
        if ($q !== '') {
            $params['q'] = $q;
        }
        if (!empty($useTags)) {
            $params['tags'] = implode(',', $useTags);
        }
        $defaultSort = $q !== '' ? 'relevance' : 'newest';
        if ($useSort !== '' && $useSort !== $defaultSort) {
            $params['sort'] = $useSort;
        }
        if ($page > 1) {
            $params['page'] = $page;
        }

        return $base . (empty($params) ? '' : ('?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)));
    }

    private function highlight(string $text, string $q): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $q = trim($q);
        if ($q === '') {
            return $escaped;
        }
        $needle = htmlspecialchars($q, ENT_QUOTES, 'UTF-8');
        $out = preg_replace('/' . preg_quote($needle, '/') . '/iu', '<mark>$0</mark>', $escaped);

        return is_string($out) ? $out : $escaped;
    }

    private function searchModelsPage(string $q, array $tags, string $sort, int $page, int $perPage): array
    {
        $params = [
            'q' => $q,
            'depth' => 1,
            'limit' => $perPage,
            'offset' => max(0, ($page - 1) * $perPage),
            'sort' => $sort,
        ];
        if (!empty($tags)) {
            $params['tag'] = implode(',', $tags);
        }
        $r = $this->hub('GET', '/admin/ysm/search?' . http_build_query($params));
        if ($r['status'] !== 200 || !is_array($r['json'])) {
            return ['total' => 0, 'results' => []];
        }

        return [
            'total' => (int) ($r['json']['total'] ?? 0),
            'results' => is_array($r['json']['results'] ?? null) ? $r['json']['results'] : [],
        ];
    }

    private function hotTagsAll(int $limit = 100): array
    {
        $r = $this->hub('GET', '/admin/ysm/tags?limit=' . $limit);

        return ($r['status'] === 200 && is_array($r['json']['tags'] ?? null)) ? $r['json']['tags'] : [];
    }

    private function hotTagLinks(array $data): array
    {
        $out = [];
        foreach (array_slice($this->hotTagsAll(100), 0, 18) as $t) {
            $tag = (string) ($t['tag'] ?? '');
            if ($tag === '') {
                continue;
            }
            $active = in_array($tag, $data['tags'], true);
            $next = $this->toggleTag($data['tags'], $tag);
            $out[] = [
                'tag' => $tag,
                'count' => (int) ($t['count'] ?? 0),
                'active' => $active,
                'url' => $this->listingUrl($data['base_url'], $data['q'], $next, $data['sort'], 1),
            ];
        }

        return $out;
    }

    private function tagGroupLinks(array $data): array
    {
        $groups = [];
        foreach ($this->hotTagsAll(100) as $t) {
            $tag = (string) ($t['tag'] ?? '');
            if ($tag === '') {
                continue;
            }
            $pos = strpos($tag, '/');
            $prefix = $pos === false ? '其他' : substr($tag, 0, $pos);
            $label = $pos === false ? $tag : substr($tag, $pos + 1);
            $next = $this->toggleTag($data['tags'], $tag);
            $groups[$prefix][] = [
                'tag' => $tag,
                'label' => $label,
                'count' => (int) ($t['count'] ?? 0),
                'active' => in_array($tag, $data['tags'], true),
                'url' => $this->listingUrl($data['base_url'], $data['q'], $next, $data['sort'], 1),
            ];
        }
        $ordered = [];
        foreach (self::TAG_GROUPS as $g) {
            if (!empty($groups[$g])) {
                $ordered[] = ['label' => $g, 'tags' => $groups[$g]];
                unset($groups[$g]);
            }
        }
        foreach ($groups as $g => $list) {
            $ordered[] = ['label' => $g, 'tags' => $list];
        }

        return $ordered;
    }

    private function toggleTag(array $tags, string $tag): array
    {
        if (in_array($tag, $tags, true)) {
            return array_values(array_filter($tags, fn ($t) => $t !== $tag));
        }
        if (count($tags) >= 6) {
            return $tags;
        }
        $tags[] = $tag;

        return $tags;
    }

    public function show(string $model)
    {
        $found = null;
        foreach ($this->allModels() as $m) {
            if (($m['id'] ?? '') === $model) {
                $found = $m;
                break;
            }
        }
        if (!$found || ($found['status'] ?? '') !== 'active' || ($found['visibility'] ?? '') !== 'public') {
            abort(404);
        }
        $found = $this->decorate($found);
        $servers = $this->servers($model);
        $loggedIn = Auth::check();
        $inCloset = $loggedIn && in_array($model, $this->closetIds($this->accountId()), true);

        return view('NjitYsm::model_show', [
            'model' => $found,
            'servers' => $servers,
            'logged_in' => $loggedIn,
            'in_closet' => $inCloset,
            'msg' => session()->pull('ysm_message'),
            'err' => session()->pull('ysm_error'),
        ]);
    }

    // ---------- 上传/管理自己的模型 ----------

    public function uploadPage()
    {
        $account = $this->accountId();
        $inCloset = array_flip($this->closetIds($account));
        $mine = [];
        foreach ($this->allModels() as $m) {
            if (($m['uploaderAccount'] ?? '') === $account) {
                $d = $this->decorate($m);
                $d['in_closet'] = isset($inCloset[$d['id']]);
                $mine[] = $d;
            }
        }

        return view('NjitYsm::upload', [
            'servers' => $this->servers(),
            'mine' => $mine,
            'default_players' => $this->defaultPlayers(),
            'msg' => session()->pull('ysm_message'),
            'err' => session()->pull('ysm_error'),
        ]);
    }

    public function upload(Request $request)
    {
        $wantsJson = $request->expectsJson() || $request->ajax();
        $error = function (string $message, int $status = 422) use ($wantsJson) {
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $message], $status);
            }

            return redirect()->to(url('user/ysm'))->with('ysm_error', $message);
        };

        $file = $request->file('model');
        if (!$file || !$file->isValid()) {
            return $error('请选择有效的模型文件（zip 或 ysm）');
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (!in_array($ext, ['zip', 'ysm'], true)) {
            return $error('仅支持 zip 或 ysm 格式：zip 需在根目录或唯一一层文件夹内包含 ysm.json；ysm 为 YSM 模组导出的加密模型单文件');
        }
        $format = $ext === 'ysm' ? 'ysm' : 'zip';
        if ($file->getSize() <= 0 || $file->getSize() > self::MAX_UPLOAD_BYTES) {
            return $error('模型文件大小需在 100MB 以内');
        }
        $autoName = (string) $request->input('auto_name', '') === '1';
        $name = trim((string) $request->input('name', ''));
        if ($autoName) {
            if (mb_strlen($name) > 100) {
                return $error('模型显示名需在 100 字以内');
            }
        } elseif ($name === '' || mb_strlen($name) > 100) {
            return $error('请填写模型显示名（100 字以内）');
        }
        $author = mb_substr(trim((string) $request->input('author', '')), 0, 100);
        $license = mb_substr(trim((string) $request->input('license', '')), 0, 100);
        $description = mb_substr(trim((string) $request->input('description', '')), 0, 2000);
        $visibility = (string) $request->input('visibility', 'private');
        if (!in_array($visibility, ['private', 'public'], true)) {
            $visibility = 'private';
        }
        $parsed = $this->parsePlayers($request->input('players'));
        if (!empty($parsed['bad'])) {
            return $error('游戏 ID 格式不正确：' . implode('、', $parsed['bad']) . '（仅字母数字下划线，1–16 位）');
        }
        $players = $parsed['players'];
        if (empty($players)) {
            $players = $this->defaultPlayers();
        }
        if (empty($players)) {
            return $error('请填写你的游戏 ID（用于把模型授权给你自己）');
        }
        if (empty($this->servers())) {
            return $error('当前没有支持 YSM 的服务器，请联系管理员');
        }

        $modelId = 'njit_' . bin2hex(random_bytes(4));
        $body = @file_get_contents($file->getRealPath());
        if ($body === false) {
            return $error('读取上传文件失败');
        }
        // 上传成功后模型默认进入自己的衣柜，不立即下发；在「我的衣柜」选择服务器后才按需下发
        $queryParams = [
            'id' => $modelId,
            'author' => $author,
            'license' => $license,
            'description' => $description,
            'uploader' => (string) (Auth::user()->nickname ?: ('UID ' . Auth::user()->uid)),
            'uploader_account' => $this->accountId(),
            'visibility' => $visibility,
            'players' => implode(',', $players),
            'format' => $format,
        ];
        if ($name !== '') {
            $queryParams['name'] = $name;
        } else {
            // 批量上传未填名称时，优先由中控读取模型元数据，缺失时回退文件名
            $queryParams['name_hint'] = mb_substr((string) pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 0, 100);
        }
        $query = http_build_query($queryParams);
        $r = $this->hub('POST', '/admin/ysm/models?' . $query, $body, [
            'Content-Type: ' . ($format === 'ysm' ? 'application/octet-stream' : 'application/zip'),
            'Content-Length: ' . strlen($body),
        ]);
        $json = is_array($r['json'] ?? null) ? $r['json'] : [];
        if ($r['status'] === 200) {
            $model = is_array($json['model'] ?? null) ? $json['model'] : [];
            $finalId = (string) ($model['id'] ?? $modelId);
            $finalName = (string) ($model['name'] ?? $name);
            $message = '模型已通过审核并提交同步（模型 ID：' . $finalId . '，' . ($visibility === 'public' ? '公开到模型库' : '仅自己可用') . '）；可在「我的衣柜」选择在哪些服务器使用';
            if ($wantsJson) {
                return response()->json([
                    'ok' => true,
                    'message' => $message,
                    'model_id' => $finalId,
                    'name' => $finalName,
                    'visibility' => $visibility,
                    'previews' => count((array) ($model['previews'] ?? [])),
                ]);
            }

            return redirect()->to(url('user/ysm'))->with('ysm_message', $message);
        }
        if ($r['status'] === 422 && ($json['error'] ?? '') === 'review_rejected') {
            return $error('AI 违法审核未通过：' . (string) ($json['reason'] ?? '内容不符合规定'));
        }
        if ($r['status'] === 503) {
            return $error('AI 审核服务暂时不可用，请稍后重试');
        }
        if ($r['status'] === 409) {
            return $error('模型 ID 冲突，请重新提交');
        }
        if ($r['status'] === 413) {
            return $error('模型文件超过中控大小上限');
        }
        $detail = (string) ($json['message'] ?? ('HTTP ' . $r['status'] . ' ' . $r['error']));
        if ($r['status'] === 422) {
            $detail = (string) ($json['message'] ?? ($format === 'ysm'
                ? 'ysm 文件校验未通过：需为 YSM 模组导出的 .ysm 模型文件'
                : '压缩包校验未通过：需在根目录或唯一一层文件夹内包含 ysm.json'));
        }

        return $error('提交中控失败：' . $detail);
    }

    public function delete(string $model)
    {
        $found = $this->findModel($model);
        if (!$found || ($found['uploaderAccount'] ?? '') !== $this->accountId()) {
            abort(403);
        }
        $r = $this->hub('DELETE', '/admin/ysm/models/' . rawurlencode($model));
        if ($r['status'] === 200) {
            return redirect()->to(url('user/ysm'))->with('ysm_message', '已删除模型 ' . $model . '，服务器将同步移除');
        }

        return redirect()->to(url('user/ysm'))->with('ysm_error', '删除失败，请稍后重试');
    }

    // ---------- 我的衣柜：加入/移出衣柜（参照皮肤流程） ----------

    private function closetResponse(Request $request, bool $ok, string $message)
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['ok' => $ok, 'message' => $message], $ok ? 200 : 422);
        }

        return $ok
            ? redirect()->back()->with('ysm_message', $message)
            : redirect()->back()->with('ysm_error', $message);
    }

    public function closetAdd(Request $request, string $model)
    {
        $account = $this->accountId();
        $found = $this->findModel($model);
        if (!$found || ($found['status'] ?? '') !== 'active') {
            return $this->closetResponse($request, false, '模型不存在或已下架');
        }
        if (($found['visibility'] ?? '') !== 'public' && ($found['uploaderAccount'] ?? '') !== $account) {
            return $this->closetResponse($request, false, '仅公开模型可加入衣柜');
        }
        $r = $this->hubJson('POST', '/admin/ysm/closet', ['account' => $account, 'model_id' => $model]);
        if ($r['status'] !== 200) {
            $detail = is_array($r['json'] ?? null) ? (string) ($r['json']['message'] ?? '') : '';

            return $this->closetResponse($request, false, $detail !== '' ? $detail : '加入衣柜失败，请稍后重试');
        }

        return $this->closetResponse($request, true, '已加入我的衣柜，可前往「我的衣柜」选择要使用的服务器');
    }

    public function closetRemove(Request $request, string $model)
    {
        $r = $this->hubJson('POST', '/admin/ysm/closet/remove', ['account' => $this->accountId(), 'model_id' => $model]);
        if ($r['status'] !== 200) {
            $detail = is_array($r['json'] ?? null) ? (string) ($r['json']['message'] ?? '') : '';
            $message = $detail !== '' ? $detail : '移出衣柜失败，请稍后重试';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['ok' => false, 'message' => $message], 502);
            }

            return redirect()->to(url('user/closet'))->with('ysm_error', $message);
        }
        $message = '已移出衣柜，并取消了该模型的使用授权';
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['ok' => true, 'message' => $message]);
        }

        return redirect()->to(url('user/closet'))->with('ysm_message', $message);
    }

    // ---------- 我的衣柜：YSM 模型与目标服务器选择 ----------

    public function closetData()
    {
        $account = $this->accountId();
        $servers = [];
        foreach ($this->servers() as $s) {
            $servers[] = [
                'id' => (string) ($s['id'] ?? ''),
                'name' => (string) ($s['name'] ?? ($s['id'] ?? '')),
                'online' => (bool) ($s['online'] ?? false),
            ];
        }
        $models = [];
        $own = [];
        $closetOrder = array_flip($this->closetIds($account));
        foreach ($this->allModels() as $m) {
            if (($m['status'] ?? '') !== 'active') {
                continue;
            }
            $id = (string) ($m['id'] ?? '');
            $isOwner = ($m['uploaderAccount'] ?? '') === $account;
            $isPublic = ($m['visibility'] ?? '') === 'public';
            if ($isOwner) {
                $own[] = ['id' => $id, 'name' => $m['name'], 'visibility' => $m['visibility']];
            }
            // 只有已加入衣柜的模型才会出现在衣柜里
            if (!isset($closetOrder[$id])) {
                continue;
            }
            if (!$isPublic && !$isOwner) {
                continue;
            }
            $d = $this->decorate($m);
            $models[] = [
                'id' => $d['id'],
                'name' => $d['name'],
                'author' => $d['author'],
                'preview_url' => $d['preview_url'],
                'visibility' => $d['visibility'],
                'owner' => $isOwner,
                'public' => $isPublic,
            ];
        }
        usort($models, function ($a, $b) use ($closetOrder) {
            return ($closetOrder[$a['id']] ?? 0) <=> ($closetOrder[$b['id']] ?? 0);
        });

        return response()->json([
            'ok' => true,
            'servers' => $servers,
            'models' => $models,
            'own' => $own,
            'selected' => $this->selections($account),
            'players' => $this->defaultPlayers(),
        ]);
    }

    public function selection(Request $request)
    {
        $payload = $request->json()->all();
        if (!is_array($payload) || empty($payload)) {
            $payload = $request->all();
        }
        $modelId = trim((string) ($payload['model_id'] ?? ''));
        $nodes = $payload['nodes'] ?? [];
        if (!is_array($nodes)) {
            $nodes = [];
        }
        $validServers = array_column($this->servers(), 'id');
        $nodes = array_values(array_intersect(array_map('strval', $nodes), $validServers));
        $found = $this->findModel($modelId);
        if (!$found || ($found['status'] ?? '') !== 'active') {
            return response()->json(['ok' => false, 'message' => '模型不存在或已下架'], 404);
        }
        if (($found['visibility'] ?? '') !== 'public') {
            return response()->json(['ok' => false, 'message' => '仅公开模型可在此选用'], 409);
        }
        $account = $this->accountId();
        if (empty($nodes)) {
            $r = $this->hubJson('POST', '/admin/ysm/models/' . rawurlencode($modelId) . '/unselect', ['account' => $account]);

            return $r['status'] === 200
                ? response()->json(['ok' => true, 'selected' => $this->selections($account)])
                : response()->json(['ok' => false, 'message' => '取消选用失败，请稍后重试'], 502);
        }
        if (!in_array($modelId, $this->closetIds($account), true)) {
            return response()->json(['ok' => false, 'message' => '请先将该模型加入我的衣柜'], 409);
        }
        $players = $this->defaultPlayers();
        if (empty($players)) {
            return response()->json(['ok' => false, 'message' => '请先在皮肤站创建你的角色（角色名即游戏 ID）'], 400);
        }
        $r = $this->hubJson('POST', '/admin/ysm/models/' . rawurlencode($modelId) . '/select', [
            'account' => $account,
            'players' => $players,
            'nodes' => $nodes,
        ]);
        if ($r['status'] !== 200) {
            $detail = is_array($r['json'] ?? null) ? (string) ($r['json']['message'] ?? '') : '';

            return response()->json(['ok' => false, 'message' => '保存失败' . ($detail !== '' ? ('：' . $detail) : '')], 502);
        }

        return response()->json(['ok' => true, 'selected' => $this->selections($account)]);
    }
}
