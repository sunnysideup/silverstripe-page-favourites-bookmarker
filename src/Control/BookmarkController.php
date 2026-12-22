<?php

namespace Sunnysideup\PageFavouritesBookmarker\Control;

use Psr\SimpleCache\CacheInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Cookie;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\Security;
use Sunnysideup\PageFavouritesBookmarker\Api\CodeMaker;
use Sunnysideup\PageFavouritesBookmarker\Model\Bookmark;
use Sunnysideup\PageFavouritesBookmarker\Model\BookmarkList;

class BookmarkController extends Controller
{
    public static function my_link(?string $action = null): string
    {
        $url = Config::inst()->get(static::class, 'url_segment');
        return Controller::join_links($url, $action);
    }

    private static string $url_segment = 'save-my-favourites';
    private static string $share_redirect_url = '/';

    private static string $backend_cookie_name = 'pf_store_code_backend';
    private static string $front_end_temporary_share_cookie_name = 'pf_store_share_bookmark_list';
    /**
     * The most bookmarks one list can hold.
     */
    private static int $max_bookmarks_per_list = 500;

    /**
     * The biggest request body (JSON) that is read, in bytes.
     */
    private static int $max_request_body_bytes = 200000;

    /**
     * The most new lists one visitor (IP address) can start in `new_lists_window_in_seconds`. 0 = no limit.
     * Behind a CDN or proxy, add an extension with `updateVisitorIp` so that this is the real visitor IP,
     * otherwise all visitors share one address.
     */
    private static int $max_new_lists_per_window = 0;

    private static int $new_lists_window_in_seconds = 3600;

    private static array $allowed_actions = [
        'events',
        'bookmarks',
        'share',
    ];



    protected ?BookmarkList $bookmarkList = null;

    public function init()
    {
        parent::init();
    }

    /**
     * Opens a shared list. A visitor who already has favourites keeps them: a link can not replace them.
     */
    public function share($request = null)
    {
        $items = (string) $request->param('ID');
        if ($items === '') {
            return $this->httpError(404, 'No items provided');
        }

        if ($this->initSession()) {
            if ($this->bookmarkList === null) {
                return $this->sendResponse(['status' => 'error', 'message' => 'Bookmark list not initialized'], 500);
            }
            if ($this->bookmarkList->Bookmarks()->count() === 0) {
                $array = array_slice(explode(',', $items), 0, $this->maxBookmarksPerList());
                $this->bookmarkList->addManyByBookmarkUrlIds($array);
            }
            $data = [];
            $data['code'] = $this->bookmarkList->Code;
            $data['numberOfBookmarks'] = $this->bookmarkList->Bookmarks()->count();
            $data['bookmarks'] = $this->bookmarkList->BookmarksAsArray();

            // render the share template
            return $this->renderWith(
                BookmarkController::class . '_share',
                [
                    'BookmarkListAsJson' => json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
                    'BookmarkListCode' => $this->bookmarkList->Code,
                    'RedirectURL' => $this->config()->get('share_redirect_url'),
                    'NameOfTemporarySharedStore' =>  $this->config()->get('front_end_temporary_share_cookie_name')
                ]
            );
        }
        return $this->httpError(
            500,
            'Could not initialize session for sharing bookmarks',

        );
    }

    public function bookmarks($request = null)
    {
        if ($this->isCrossSiteRequest()) {
            return $this->httpError(403, 'Cross-site requests are not allowed');
        }
        $data = $this->getRequestJson();
        $code = $this->getCodeFromData($data);
        $bookmarks = is_array($data['bookmarks'] ?? null) ? array_slice($data['bookmarks'], 0, $this->maxBookmarksPerList()) : [];
        if (! $this->initSession($code)) {
            return $this->httpError(429, 'Too many new lists. Please try again later.');
        }
        if ($this->bookmarkList) {
            foreach ($bookmarks as $bookmark) {
                if (is_array($bookmark) && ! empty($bookmark['url'])) {
                    $this->addBookmarkInner($bookmark);
                }
            }
            return $this->sendResponse([
                'bookmarks' => $this->bookmarkList->BookmarksAsArray(),
            ]);
        } else {
            return $this->sendResponse(['status' => 'error', 'message' => 'Bookmark list not found'], 404);
        }
    }


    public function events()
    {
        if ($this->isCrossSiteRequest()) {
            return $this->httpError(403, 'Cross-site requests are not allowed');
        }
        $data = $this->getRequestJson();
        $code = $this->getCodeFromData($data);
        if (! $this->initSession($code)) {
            return $this->httpError(429, 'Too many new lists. Please try again later.');
        }
        if ($this->bookmarkList && $this->bookmarkList->exists()) {
            $payload = is_array($data['payload'] ?? null) ? $data['payload'] : null;
            if (isset($data['type']) && is_string($data['type'])) {
                switch ($data['type']) {
                    case 'removed':
                        return $this->removeBookmark($payload);
                    case 'added':
                        return $this->addBookmark($payload);
                    case 'reordered':
                        return $this->resortBookmarks($payload);
                    default:
                        return $this->sendResponse(['status' => 'error', 'message' => 'Unknown action'], 400);
                }
            }
            return $this->sendResponse(['status' => 'error', 'message' => 'No action specified'], 400);
        }
        return $this->httpError(500, 'Session initialization failed');
    }

    protected function addBookmark(?array $payload = null)
    {
        if ($payload) {
            $outcome = $this->addBookmarkInner($payload);
            if ($outcome) {
                return $this->sendResponse();
            } else {
                return $this->sendResponse(
                    ['status' => 'error', 'message' => 'Failed to add bookmark'],
                    400
                );
            }
        }

        return $this->sendResponse(
            ['status' => 'error', 'message' => 'No data received for bookmark'],
            400
        );
    }

    protected function addBookmarkInner(?array $payload = null): Bookmark|null
    {
        if ($payload && $this->bookmarkList->Bookmarks()->count() < $this->maxBookmarksPerList()) {
            $url = $this->getPayloadString($payload, 'url', 755);
            if ($url === '') {
                return null;
            }
            return $this->bookmarkList->addByVars(
                [
                    'URL' => $url,
                    'Title' => $this->getPayloadString($payload, 'title', 255),
                    'ImageLink' => $this->getPayloadString($payload, 'imagelink', 755),
                    'Description' => $this->getPayloadString($payload, 'description', 1000),
                ]
            );
        }
        return null;
    }

    protected function removeBookmark(?array $payload = null)
    {
        if ($payload) {
            $this->bookmarkList->removeByUrl($this->getPayloadString($payload, 'url', 755));
            return $this->sendResponse();
        }

        return $this->sendResponse(['status' => 'error', 'message' => 'No data received for bookmark'], 400);
    }

    protected function resortBookmarks(?array $payload = null)
    {
        $from = isset($payload['from']) && is_numeric($payload['from']) ? (int) $payload['from'] : -1;
        $to = isset($payload['to']) && is_numeric($payload['to']) ? (int) $payload['to'] : -1;
        if ($from >= 0 && $to >= 0 && $from !== $to) {
            $fromObj = $this->bookmarkList->Bookmarks()->limit(1, $from)->first();
            $toObj = $this->bookmarkList->Bookmarks()->limit(1, $to)->first();
            if ($fromObj && $toObj) {
                $fromObj->SortOrder = $toObj->SortOrder;
                $fromObj->write();
                $toObj->SortOrder = $fromObj->SortOrder + 1;
                $toObj->write();
            }
            if ($from > $to) {
                // lets say from 12 to 4 then we need to move all objects from 5 to 11 up by one
                // the ones below 4 will not change
                // the ones above 12 will not change
                $objectsToResort = $this->bookmarkList->Bookmarks()
                    ->filter(['SortOrder:GreaterThan' => $to, 'SortOrder:LessThan' => $from])
                    ->exclude(['ID' => [$fromObj->ID, $toObj->ID]])
                    ->sort('SortOrder', 'ASC');
                foreach ($objectsToResort as $object) {
                    $object->SortOrder += 1;
                    $object->write();
                }
            } else {
                // lets say from 4 to 12 then we need to move all objects from 5 to 11 down by one
                // the ones below 4 will not change
                // the ones above 12 will not change
                $objectsToResort = $this->bookmarkList->Bookmarks()
                    ->filter(['SortOrder:GreaterThan' => $from, 'SortOrder:LessThan' => $to])
                    ->exclude(['ID' => [$fromObj->ID, $toObj->ID]])
                    ->sort('SortOrder', 'ASC');
                foreach ($objectsToResort as $object) {
                    $object->SortOrder -= 1;
                    $object->write();
                }
            }
        }
        return $this->sendResponse();
    }

    protected function updateListOfBookmarks()
    {
        // Logic to update the list of bookmarks
    }

    protected function initSession(?string $codeFromFrontEnd = ''): bool
    {
        $member = Security::getCurrentUser();
        $filter = [];
        if ($member) {
            $filter = [
                'MemberID' => $member->ID,
            ];
        } else {
            if (! $codeFromFrontEnd) {
                $codeCookieName = $this->config()->get('backend_cookie_name');
                $codeFromFrontEnd = Cookie::get($codeCookieName);
                if (! $codeFromFrontEnd) {
                    $codeFromFrontEnd = CodeMaker::make_alpha_num_code(12);
                    Cookie::set($codeCookieName, $codeFromFrontEnd, 99999, '/', null, true, true);
                }
            }
            $filter['Code'] = $codeFromFrontEnd;
        }
        $this->bookmarkList = BookmarkList::get()->filter($filter)->first();
        if (! $this->bookmarkList) {
            if ($this->isNewListThrottled()) {
                return false;
            }
            $this->bookmarkList = BookmarkList::create($filter);
        }
        $this->bookmarkList->write(false, false, true);
        return $this->bookmarkList->exists();
    }

    protected function sendResponse(?array $data = [], ?int $status = 200): HTTPResponse
    {
        if (!isset($data['status'])) {
            $data['status'] = 'success';
        }
        $data['numberOfBookmarks'] = $this->bookmarkList->Bookmarks()->count();
        $data['shareLink'] = $this->bookmarkList->ShareLink();
        $data['code'] = $this->bookmarkList->Code;
        return HTTPResponse::create()
            ->setBody(json_encode($data))
            ->addHeader('Content-type', 'application/json')
            ->setStatusCode($status);
    }

    protected function getRequestJson(): array
    {
        $jsonString = $this->getRequest()->getBody();
        if (empty($jsonString) || strlen($jsonString) > (int) $this->config()->get('max_request_body_bytes')) {
            return [];
        }
        $data = json_decode($jsonString, true);

        return is_array($data) ? $data : [];
    }

    protected function getCodeFromData(array $data): string
    {
        return is_string($data['code'] ?? null) ? CodeMaker::sanitize_code($data['code']) : '';
    }

    protected function getPayloadString(array $payload, string $key, int $maxLength): string
    {
        $value = $payload[$key] ?? '';

        return is_string($value) ? mb_substr(trim($value), 0, $maxLength) : '';
    }

    protected function maxBookmarksPerList(): int
    {
        return max(1, (int) $this->config()->get('max_bookmarks_per_list'));
    }

    /**
     * Browsers say where a request comes from. A page on another site must not change someone's favourites.
     */
    protected function isCrossSiteRequest(): bool
    {
        return 'cross-site' === strtolower((string) $this->getRequest()->getHeader('Sec-Fetch-Site'));
    }

    /**
     * Counts a new list for the visitor IP, returns true when the visitor has started too many.
     * Fails open if there is no IP or the cache is not available.
     */
    protected function isNewListThrottled(): bool
    {
        $max = (int) $this->config()->get('max_new_lists_per_window');
        $ip = $this->getVisitorIp();
        if ($max < 1 || $ip === '') {
            return false;
        }

        $window = max(1, (int) $this->config()->get('new_lists_window_in_seconds'));
        $key = 'newlists' . md5(strtolower($ip));
        try {
            $cache = Injector::inst()->get(CacheInterface::class . '.pageFavouritesNewLists');
            $data = $cache->get($key);
            if (! is_array($data) || ! isset($data['count'], $data['start']) || (time() - (int) $data['start']) >= $window) {
                $data = ['count' => 0, 'start' => time()];
            }
            if ((int) $data['count'] >= $max) {
                return true;
            }
            ++$data['count'];
            $cache->set($key, $data, max(1, $window - (time() - (int) $data['start'])));
        } catch (\Throwable $throwable) {
            return false;
        }

        return false;
    }

    /**
     * Extensions can change this with `updateVisitorIp(&$ip)`, e.g. to use the real IP behind a CDN.
     */
    protected function getVisitorIp(): string
    {
        $ip = (string) $this->getRequest()->getIP();
        $this->extend('updateVisitorIp', $ip);

        return $ip;
    }
}
