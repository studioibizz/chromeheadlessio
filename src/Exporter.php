<?php

namespace chromeheadlessio;

class Exporter
{
    /**
     * Every export works in its own folder with this prefix, so leftovers of a killed process
     * can be recognized and removed safely
     */
    const WORK_DIR_PREFIX = 'chromeheadlessio_';

    const USER_AGENT = 'chromeheadlessio-php-client';

    const CONNECT_TIMEOUT = 10;
    const ASSET_TIMEOUT = 15;
    const REQUEST_TIMEOUT = 60;

    public $settings;
    public $authentication;

    /**
     * Assets that could not be downloaded during the last export, as url => reason
     *
     * @var array<string, string>
     */
    protected $failedAssets = [];

    /**
     * @return array<string, string> url => reason
     */
    function getFailedAssets()
    {
        return $this->failedAssets;
    }

    /**
     * Download an asset. A failure is remembered instead of thrown: one missing image should not
     * cost the visitor the whole document.
     *
     * @param string $url
     *
     * @return string Empty when the download failed
     */
    protected function fetchAsset($url)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => (int) self::get($this->settings, 'assetTimeout', self::ASSET_TIMEOUT),
            CURLOPT_USERAGENT => self::USER_AGENT,
        ]);
        $content = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($content === false) {
            $this->failedAssets[$url] = curl_error($ch);
            return '';
        }
        if ($status !== 200) {
            $this->failedAssets[$url] = "HTTP $status";
            return '';
        }
        if ($content === '') {
            $this->failedAssets[$url] = 'empty response';
        }
        return $content;
    }

    static function url_get_contents($url)
    {
        // echo "url_get_contents url=$url<br>";
        try {
            if (function_exists('file_get_contents')) {
                $url_get_contents_data = file_get_contents($url);
            } elseif (function_exists('fopen') && function_exists('stream_get_contents')) {
                $handle = fopen($url, "r");
                $url_get_contents_data = stream_get_contents($handle);
            } elseif (function_exists('curl_exec')) {
                $conn = curl_init($url);
                curl_setopt($conn, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($conn, CURLOPT_FRESH_CONNECT,  true);
                curl_setopt($conn, CURLOPT_RETURNTRANSFER, 1);
                $url_get_contents_data = (curl_exec($conn));
                curl_close($conn);
            } else {
                $url_get_contents_data = false;
            }
            return $url_get_contents_data;
        } catch (\Exception $e) {
            // var_dump($e); exit;
        }
        return "";
    }

    static function get($arr, $keys, $default = null)
    {
        if (!is_array($arr)) {
            return $default;
        }
        if (is_array($keys) and count($keys) > 0) {
            foreach ($keys as $key) {
                $arr = self::get($arr, $key, $default);
            }
            return $arr;
        }
        if (is_string($keys) || is_int($keys)) {
            return isset($arr[$keys]) ? $arr[$keys] : $default;
        }
        return $default;
    }

    function __construct($authentication = null)
    {
        $this->authentication = $authentication;
    }

    function zipWholeFolder($path, $zipName)
    {
        // Get real path for our folder
        $realPath = realpath($path);

        // Initialize archive object
        $zip = new \ZipArchive();
        $zip->open($zipName, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        // Create recursive directory iterator
        /** @var SplFileInfo[] $files */
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($realPath),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $name => $file) {
            // Skip directories (they would be added automatically)
            if (!$file->isDir()) {
                // Get real and relative path for current file
                $filePath = $file->getRealPath();
                $relativePath = substr((string) $filePath, strlen((string) $realPath) + 1);

                // Add current file to archive
                $zip->addFile($filePath, $relativePath);
            }
        }

        // Zip archive will be created only after closing object
        $zip->close();
    }

    function replaceUrls(
        $content,
        $rp,
        &$fileList,
        $scheme,
        $httpHost,
        $baseUrl,
        $tempPath
    ) {
        $numGroup = 0;
        $regex = '~\{group(\d+)\}~';
        preg_match_all($regex, $rp["replace"], $matches);
        // echo "group matches = "; print_r($matches); echo "<br>";
        foreach ($matches[1] as $match) {
            if ((int)$match > $numGroup)
                $numGroup = (int)$match;
        }
        $urlOrder = 1;
        while (strpos((string) $rp["urlGroup"], "{group$urlOrder}") === false) {
            $urlOrder += 1;
        }
        // echo "numGroup = $numGroup <br>";
        // echo "urlOrder = $urlOrder <br>";
        $loopState = ['continue' => true];
        while ($loopState['continue']) {
            $loopState['continue'] = false;
            $content = preg_replace_callback(
                $rp["regex"],
                function ($matches) use (
                    $rp,
                    &$fileList,
                    $scheme,
                    $httpHost,
                    $baseUrl,
                    $tempPath,
                    $numGroup,
                    $urlOrder,
                    &$loopState
                ) {
                    // echo "matches = "; print_r($matches); echo "<br>";
                    $match = $matches[0];
                    // echo "match = $match <br>";
                    $url = $matches[$urlOrder];
                    $urlOffset = strpos((string) $match, (string) $url);
                    $url = str_replace('\\', "", (string) $url);
                    // echo "url1 = $url <br>";

                    // Nothing to download: empty, a fragment such as url(#gradient) or inline data
                    if ($url === '' || $url[0] === '#' || stripos($url, 'data:') === 0) {
                        return $match;
                    }

                    if (substr($url, 0, 2) === '//') {
                        $url = $scheme . ":" . $url;
                    } else if (substr($url, 0, 1) === '/') {
                        $url = $httpHost . $url;
                    } else if (substr($url, 0, 4) !== 'http') {
                        $url = $baseUrl . '/' . $url;
                    }
                    // The replaced content is searched again, so a url can already be a local file name
                    $localName = $matches[$urlOrder];
                    if (!isset($fileList['saved'][$localName])) {
                        if (!isset($fileList['hashed'][$url])) {
                            // Hash the complete url: two folders can hold a file with the same name
                            $localName = md5($url);
                            if ($matches[1] === 'link' || substr($url, -4) === '.css') {
                                $localName .= '.css';
                            }
                            if ($matches[1] === 'script' || substr($url, -3) === '.js') {
                                $localName .= '.js';
                            }
                            // Registered before the download, so a failed asset is tried only once
                            $fileList['hashed'][$url] = $localName;
                            $fileList['saved'][$localName] = true;

                            $fileContent = $this->fetchAsset($url);
                            if ($fileContent !== '') {
                                if (substr($localName, -4) === '.css') {
                                    $urlRP = [
                                        "regex" => '~url\(["\']*([^"\'\)]+)["\']*\)~',
                                        "replace" => "url('{group1}')",
                                        "urlGroup" => "{group1}"
                                    ];
                                    $fileContent = $this->replaceUrls(
                                        $fileContent,
                                        $urlRP,
                                        $fileList,
                                        $scheme,
                                        $httpHost,
                                        dirname($url),
                                        $tempPath
                                    );
                                }
                                file_put_contents($tempPath . "/" . $localName, $fileContent);
                            }
                        }
                        $localName = $fileList['hashed'][$url];
                    }
                    $subMatch = substr($match, 0, $urlOffset);
                    $repSubMatch = $this->replaceUrls(
                        $subMatch,
                        $rp,
                        $fileList,
                        $scheme,
                        $httpHost,
                        $baseUrl,
                        $tempPath
                    );
                    if ($repSubMatch !== $subMatch) {
                        // echo "subMatch = $subMatch <br>";
                        // echo "repSubMatch = $repSubMatch <br>";
                        $loopState['continue'] = true;
                        $replaceStr = $repSubMatch
                            . substr($match, $urlOffset, strlen($match));
                        // echo "recursive replaceStr = $replaceStr <br>";
                        return $replaceStr;
                    }
                    $replaceStr = $rp["replace"];
                    for ($j = 1; $j <= $numGroup; $j += 1) {
                        $groupStr = $j === $urlOrder ? $localName : $matches[$j];
                        $replaceStr = str_replace("{group$j}", $groupStr, $replaceStr);
                    }
                    // echo "regex replaceStr = $replaceStr <br>";
                    return $replaceStr;
                },
                $content
            );
        }
        return $content;
    }

    /**
     * Create the folder that holds every temporary file of one export
     *
     * @return string
     */
    protected function createWorkDir()
    {
        $workDir = $this->getTempFolder() . "/" . self::WORK_DIR_PREFIX . bin2hex(random_bytes(16));

        // "finally" is skipped by exit() and by fatal errors such as a memory or time limit
        register_shutdown_function(function () use ($workDir) {
            $this->removeWorkDir($workDir);
        });

        if (!mkdir($workDir, 0700)) {
            throw new \Exception("Could not create temporary folder $workDir");
        }
        return $workDir;
    }

    /**
     * Remove the temporary files of one export. Only touches a folder made by createWorkDir().
     *
     * @param string $workDir
     *
     * @return void
     */
    protected function removeWorkDir($workDir)
    {
        if (strpos(basename($workDir), self::WORK_DIR_PREFIX) !== 0 || is_link($workDir) || !is_dir($workDir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($workDir);
    }

    function saveTempContent($content, $workDir)
    {
        $settings = $this->settings;
        $tempZipName = basename($workDir) . ".zip";
        $tempZipPath = $workDir . "/" . $tempZipName;
        $tempPath = $workDir . "/content";
        mkdir($tempPath, 0700);

        $scheme = $this->getLocalProtocol();
        $httpHost = self::get($settings, 'httpHost', $this->getLocalHttpHost());
        $baseUrl = self::get(
            $settings,
            'url',
            self::get($settings, 'baseUrl', $this->getLocalUrl())
        );
        // echo $baseUrl; echo "<br>";
        $parseUrl = parse_url($baseUrl);
        // echo "parseUrl ="; print_r($parseUrl); echo "<br>";
        if (!empty($parseUrl["host"])) {
            $scheme   = isset($parseUrl['scheme']) ?
                $parseUrl['scheme'] : $this->getLocalProtocol();
            // $scheme .= "://";
            $host = $parseUrl['host'];
            $port = isset($parseUrl['port']) ? ':' . $parseUrl['port'] : '';
            $user = isset($parseUrl['user']) ? $parseUrl['user'] : '';
            $pass = isset($parseUrl['pass']) ? ':' . $parseUrl['pass']  : '';
            $pass = ($user || $pass) ? "$pass@" : '';
            $path = isset($parseUrl['path']) ? $parseUrl['path'] : '';
            if (substr($path, -4) === '.php') {
                $path = explode("/", $path);
                array_pop($path);
                $path = implode("/", $path);
            }
            $httpHost = "$scheme://$user$pass$host$port";
            $baseUrl = "$httpHost$path";
        } else {
            $baseUrl = substr($baseUrl, 0, strrpos($baseUrl, "/"));
        }
        while (substr($baseUrl, -1) === "/") {
            $baseUrl = substr($baseUrl, 0, strlen($baseUrl) - 1);
        }

        $resourcePatterns = [
            [
                "regex" => '~<(link)([^>]+)href=["\']([^"\'>]*)["\']~',
                "replace" => "<{group1}{group2}href='{group3}'",
                "urlGroup" => "{group3}"
            ],
            [
                "regex" => '~<(script|img|iframe)([^>]+)src=["\']((?!data)[^"\'>]*)["\']~',
                "replace" => "<{group1}{group2}src='{group3}'",
                "urlGroup" => "{group3}"
            ],
            [
                "regex" => '~url\(["\']*([^"\'\)]+)["\']*\)~',
                "replace" => "url('{group1}')",
                "urlGroup" => "{group1}"
            ],
        ];
        $paramRPs = self::get($settings, 'resourcePatterns', []);
        $resourcePatterns = array_merge($resourcePatterns, $paramRPs);
        $fileList = ['saved' => [], 'hashed' => []];
        foreach ($resourcePatterns as $rp) {
            $content = $this->replaceUrls(
                $content,
                $rp,
                $fileList,
                $scheme,
                $httpHost,
                $baseUrl,
                $tempPath
            );
        }

        // echo htmlentities($content); 
        // exit();

        $exportHtmlPath = $tempPath . "/" . "export.html";
        if (empty($content)) {
            throw new \Exception("Empty export content");
            return false;
        }
        if (file_put_contents($exportHtmlPath, $content)) {
            $this->zipWholeFolder($tempPath, $tempZipPath);
            return [$exportHtmlPath, $tempZipPath, $tempZipName];
        } else {
            throw new \Exception("Could not save content to temporary folder");
            return false;
        }
    }

    function getTempFolder()
    {
        $useLocalTempFolder = isset($this->settings['useLocalTempFolder']) ?
            $this->settings['useLocalTempFolder'] : false;
        if ($useLocalTempFolder) {
            // $path = dirname(__FILE__);
            $path = dirname($_SERVER['SCRIPT_FILENAME']);
            if (!is_dir(realpath($path) . "/tmp")) {
                mkdir(realpath($path) . "/tmp");
            }
            return realpath($path) . "/tmp";
        }
        return sys_get_temp_dir();
    }

    function getLocalProtocol()
    {
        $https = self::get($_SERVER, 'HTTPS', '');
        $forwardedProto = self::get($_SERVER, 'HTTP_X_FORWARDED_PROTO', '');
        if (
            $https == 1 ||
            strcasecmp($https, 'on') === 0  ||
            strcasecmp($forwardedProto, 'https') === 0
        )
            return 'https';
        return 'http';
    }

    function getLocalHttpHost()
    {
        $localProtocal = $this->getLocalProtocol();
        $localHost = self::get($_SERVER, 'HTTP_HOST', '127.0.0.1');
        $localHttpHost = "$localProtocal://$localHost";
        return $localHttpHost;
    }

    function getLocalUrl()
    {
        $localHttpHost = $this->getLocalHttpHost();
        $uri = $_SERVER["REQUEST_URI"];
        return $localHttpHost . $uri;
    }

    function cloudRequest($format = 'pdf', $options = [])
    {
        ob_start();
        $this->failedAssets = [];
        try {
            $workDir = $this->createWorkDir();
            try {
                return $this->sendRequest($format, $options, $workDir);
            } finally {
                // curl_exec() has returned by now, so the zip is completely sent or has failed
                $this->removeWorkDir($workDir);
                $this->logFailedAssets();
            }
        } finally {
            ob_end_clean();
        }
    }

    protected function logFailedAssets()
    {
        if (!$this->failedAssets) {
            return;
        }
        $lines = [];
        foreach ($this->failedAssets as $url => $reason) {
            $lines[] = "$url ($reason)";
        }
        error_log("chromeheadlessio: " . count($lines) . " asset(s) missing in export: " . implode(", ", $lines));
    }

    protected function sendRequest($format, $options, $workDir)
    {
        $secretToken = self::get($this->authentication, 'secretToken', '');
        $headers = array(
            "Content-Type:multipart/form-data",
            "Authorization: Bearer $secretToken",
        );

        $settings = $this->settings;
        $html = self::get($settings, 'html', '');
        if (empty($html)) {
            $url = self::get($settings, 'url', null);
            $html = file_get_contents($url);
        }

        list($exportHtmlPath, $tempZipPath, $tempZipName) = $this->saveTempContent($html, $workDir);

        $margin = isset($options['margin']) ? $options['margin'] : null;
        if (is_string($margin)) {
            $options['margin'] = [
                'top' => $margin,
                'top' => $margin,
                'right' => $margin,
                'top' => $margin,
            ];
        }

        $file_name_with_full_path = $tempZipPath;
        $postfields = array(
            'exportFormat' => $format, //pdf, png or jpeg
            'waitUntil' => self::get($settings, 'pageWaiting', 'load'), //load, omcontentloaded, networkidle0, networkidle2
            'engine' => self::get($settings, 'engine', 'chromeheadless'), //default null or using chrome headless, "wkhtmltopdf"
            'fileToExport' => curl_file_create($file_name_with_full_path, 'application/zip', $tempZipName),
            'options' => ! empty($options) ? json_encode($options) : "{}"
        );
        $ch = curl_init();
        // $CLOUD_EXPORT_SERVICE = "http://localhost:1982";
        // $CLOUD_EXPORT_SERVICE = "http://localhost:8000";
        $CLOUD_EXPORT_SERVICE = "https://service.chromeheadless.io";
        $serviceHost = self::get($settings, 'serviceHost', $CLOUD_EXPORT_SERVICE);
        $serviceHost = rtrim($serviceHost, "/");
        $target_url = self::get($settings, 'serviceUrl', $serviceHost . "/api/export");

        $curlOptions = array(
            CURLOPT_URL => $target_url,
            CURLOPT_HEADER => false, //don't include header in response
            CURLOPT_POST => 1,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $postfields,
            CURLOPT_INFILESIZE => filesize($file_name_with_full_path),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => (int) self::get($settings, 'requestTimeout', self::REQUEST_TIMEOUT),
            // CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4
        ); // cURL options
        curl_setopt_array($ch, $curlOptions);
        $response = curl_exec($ch);
        $cInfo = curl_getinfo($ch);
        // echo "cInfo = "; print_r($cInfo); echo "<br>";
        // echo "response = $response <br>";
        // exit();
        if (curl_errno($ch)) {
            $errmsg = curl_error($ch);
            throw new \Exception("Error when sending request: $errmsg");
        } else if ($cInfo['http_code'] != 200) {
            $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $header = substr($response, 0, $headerSize);
            $body = substr($response, $headerSize);
            throw new \Exception("Request failed: " . $header . $body, $cInfo['http_code']);
        }
        curl_close($ch);
        // file_put_contents('export.jpeg', $response);
        return $response;
    }
}
