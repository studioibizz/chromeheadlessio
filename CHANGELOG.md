# Change Log

## Unreleased
1. Remove the temporary folder and zip of every export, also after a failed request, a timeout, `exit` or a fatal error. The settings to do this only for a local temp folder are gone: they emptied the whole folder, including exports that were still running.
2. Keep all temporary files of an export in one folder with the prefix `chromeheadlessio_`.
3. Verify the SSL certificate of the export service.
4. Add timeouts: 60 seconds for the export (`requestTimeout`) and 15 seconds per asset (`assetTimeout`).
5. Skip and log assets that fail to download (`getFailedAssets()`), and try each of them only once.
6. Send the user agent `chromeheadlessio-php-client` when downloading assets.
7. Fix assets with the same file name in different folders overwriting each other.

## Version 1.4.0
1. Fix dynamic property warning in PHP 8.2.
2. Fix margin issue: auto convert string to array. 

## Version 1.3.1
1. Fix Content-Type in sendToBrowser.

## Version 1.3.0
1. Add "serviceHost", "serviceUrl" setting to use a local cloud server.

## Version 1.2.0
1. Add exception catcher for url_get_content.
2. Fix handler's save's $filePath case sensitivity typo.

## Version 1.1.0

1. Replace url in every css file with downloaded files using relative path from the css file.

## Version 1.0.0

1. Replace file_get_contents with general url_get_contents using file_get_contents, fopen, or curl.

## Version 0.7.0

## Version 0.6.0