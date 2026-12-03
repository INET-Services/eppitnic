<?php

namespace Eppitnic\Epp\Transport;

use Eppitnic\Support\PhpCurl;

/**
 * A simple class handling HTTP sessions through cURL.
 *
 * LICENSE:
 *
 * Copyright (c) Günther Mair <info@inet-services.it>
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without
 * modification, are permitted provided that the following conditions are met:
 *
 * 1) Redistributions of source code must retain the above copyright notice,
 *    this list of conditions and the following disclaimer.
 * 2) Redistributions in binary form must reproduce the above copyright notice,
 *    this list of conditions and the following disclaimer in the documentation
 *    and/or other materials provided with the distribution.
 * 3) Neither the name of Günther Mair nor the names of its contributors may be
 *    used to endorse or promote products derived from this software without
 *    specific prior written permission.
 *
 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS"
 * AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE
 * IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE
 * ARE DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE
 * LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR
 * CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF
 * SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS
 * INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN
 * CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
 * ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE
 * POSSIBILITY OF SUCH DAMAGE.
 *
 * @category    Net
 * @package     Eppitnic\Epp\Transport\Curl
 * @author      Günther Mair <info@inet-services.it>
 * @license     http://opensource.org/licenses/bsd-license.php New BSD License
 */

class Curl implements Transport
{
  /** seconds for the whole request, and for connecting alone */
  private const TIMEOUT = 30;
  private const CONNECT_TIMEOUT = 10;

  protected $_useragent = 'PHP Eppitnic\Epp\Transport\Curl 1.1';
  protected $_url;
  protected $_port;
  protected $_certFile;

  /**
   * The cookie jar, in process memory rather than a file -- see the class
   * docblock. name => value, seeded via setCookies() and grown by every
   * Set-Cookie a query() receives.
   *
   * @var array<string, string>
   */
  protected array $_cookies = [];

  protected $_postHeaders = array('Expect:');
  protected $_interface = "";
  protected $_debugFile = false;

  protected $_status;
  protected $_headers;
  protected $_body;
  protected $_error;

  public function __construct(string $url) {
    $this->_url = $url;
  }

  public function __destruct() {
    if ($this->_debugFile !== false)
      fclose($this->_debugFile);
  }

  public function setClientCert(string $certFile): void {
    $this->_certFile = $certFile;
  }

  public function setInterface(string $interface): void {
    $this->_interface = $interface;
  }

  /**
   * Log every exchange to $file, created 0600, masked by mask(). A file that
   * cannot be opened only warns: debugging must not stop the registry
   * traffic it is meant to observe.
   */
  public function setDebugFile(string $file): void {
    $new = ! file_exists($file);
    $umask = umask(0077);
    $handle = @fopen($file, 'a');
    umask($umask);

    if ($handle === false) {
      error_log("eppitnic: debug file '{$file}' is not writable -- registry traffic is not being logged");
      return;
    }
    if ($new) {
      @chmod($file, 0600);
    }
    $this->_debugFile = $handle;
  }

  /**
   * Passwords, auth codes and credential headers out of a debug log entry:
   * <pw>/<newPW> in any namespace (login, domain and contact auth codes),
   * Authorization, and every cookie value (the registry session).
   */
  public static function mask(string $text): string {
    $text = (string) preg_replace('#<((?:[\w-]+:)?(?:pw|newPW))(\s[^>]*)?>[^<]*</\1>#', '<$1$2>***</$1>', $text);

    return (string) preg_replace_callback(
      '/^((?:[<>] )?)(Authorization|Cookie|Set-Cookie):([^\r\n]*)/mi',
      function (array $m): string {
        $value = strcasecmp($m[2], 'Authorization') === 0
          ? ' ***'
          : preg_replace('/=[^;]*/', '=***', $m[3]);
        return $m[1] . $m[2] . ':' . $value;
      },
      $text
    );
  }

  public function setCookies(array $cookies): void {
    $this->_cookies = $cookies;
  }

  public function getCookies(): array {
    return $this->_cookies;
  }

  public function setPort(int $port): void {
    $this->_port = $port;
  }

  public function setHeaders(array $headers): void {
    $this->_postHeaders = array_merge($this->_postHeaders, (array)$headers);
  }

  public function query(?string $postFields = null): string {
    // thrown here, not in Client's constructor: that is also built by routes
    // and commands that only read the local database
    if (($problem = PhpCurl::problem()) !== null) {
      throw new \RuntimeException("cannot reach the registry: {$problem}");
    }

    $ch = curl_init();

    curl_setopt($ch, CURLOPT_URL, $this->_url);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $this->_postHeaders);
    curl_setopt($ch, CURLOPT_TIMEOUT, self::TIMEOUT);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
    // an EPP command is never re-sent to wherever a redirect points
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    if ( ! empty($this->_cookies)) {
      curl_setopt($ch, CURLOPT_COOKIE, Cookies::header($this->_cookies));
    }
    curl_setopt($ch, CURLOPT_USERAGENT, $this->_useragent);
    curl_setopt($ch, CURLOPT_POST, true);
    if ($postFields != null) {
      curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    }
    if ( ! empty($this->_port)) {
      curl_setopt($ch, CURLOPT_PORT, $this->_port);
    }
    if ( ! empty($this->_interface)) {
      curl_setopt($ch, CURLOPT_INTERFACE, $this->_interface);
    }
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    if ( ! empty($this->_certFile)) {
      curl_setopt($ch, CURLOPT_SSLCERT, $this->_certFile);
    }
    // verbose output goes to a buffer first, so mask() sees it too
    $verbose = false;
    if ($this->_debugFile !== false) {
      $verbose = fopen('php://temp', 'w+');
      curl_setopt($ch, CURLINFO_HEADER_OUT, 1);
      curl_setopt($ch, CURLOPT_VERBOSE, true);
      curl_setopt($ch, CURLOPT_STDERR, $verbose);
    }

    $response = curl_exec($ch);
    $header_size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $this->_status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $this->_headers = substr($response, 0, $header_size);
    $this->_body = substr($response, $header_size);
    $this->_error = ($response === false) ? curl_error($ch) : "";
    // grow the jar with whatever this response set, rather than replace it --
    // a registry that only refreshes one of several cookies must not lose the
    // others
    $this->_cookies = array_merge($this->_cookies, Cookies::parse($this->_headers));
    $header_out = curl_getinfo($ch, CURLINFO_HEADER_OUT);
    // no curl_close(): a no-op since PHP 8.0 (CurlHandle is freed by the GC)
    // and deprecated outright since 8.5, where calling it warns on every query

    // write debug information
    if ($this->_debugFile && $verbose !== false) {
      rewind($verbose);
      fwrite($this->_debugFile, self::mask(
        "==== " . date("c") . " " . $this->_url . " ====\n" .
        stream_get_contents($verbose) .
        "==== START OUTPUT ====\n" .
        $header_out . $postFields .
        "\n==== END OUTPUT ====\n" .
        "==== START INPUT ====\n" .
        $response .
        "\n==== END INPUT ====\n\n"));
      fclose($verbose);
    }

    return $this->_body;
  }

  public function getHttpStatus(): int {
    return $this->_status;
  }

  public function getHttpHeaders(): string {
    return $this->_headers;
  }

  public function getHttpError(): string {
    return $this->_error;
  }
}
