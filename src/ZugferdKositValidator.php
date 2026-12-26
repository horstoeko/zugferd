<?php

declare(strict_types=1);

/**
 * This file is a part of horstoeko/zugferd.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace horstoeko\zugferd;

use DOMDocument;
use DOMXPath;
use horstoeko\stringmanagement\FileUtils;
use horstoeko\stringmanagement\PathUtils;
use horstoeko\stringmanagement\StringUtils;
use JMS\Serializer\Exception\RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Class representing the validator against Schematron (Kosit) for documents.
 * This class requires a JAVA running setup
 *
 * @category Zugferd
 * @author   D. Erling <horstoeko@erling.com.de>
 * @license  https://opensource.org/licenses/MIT MIT
 * @see      https://github.com/horstoeko/zugferd
 */
class ZugferdKositValidator
{
    /**
     * Message Type "Internal Error"
     */
    protected const MSG_TYPE_INTERNALERROR = 'internalerror';

    /**
     * Message Type "Validation Error"
     */
    protected const MSG_TYPE_VALIDATIONERROR = 'validationerror';

    /**
     * Message Type "Validation Warning"
     */
    protected const MSG_TYPE_VALIDATIONWARNING = 'validationwarning';

    /**
     * Message Type "Validation info"
     */
    protected const MSG_TYPE_VALIDATIONINFORMATION = 'validationinformation';

    /**
     * Message Type "Process Output"
     */
    protected const MSG_TYPE_PROCESSOUTPUT = 'processoutput';

    /**
     * The invoice document reference
     *
     * @var null|string|ZugferdDocument
     */
    private $document;

    /**
     * Internal message bag
     *
     * @var array<int, array{type: string, message: string}>
     */
    private $messageBag = [];

    /**
     * Internal flag which indicates that the validation application was
     * actually executed. As long as this is false the document was never
     * checked, so no statement about its validity can be made
     *
     * @var bool
     */
    private $validationExecuted = false;

    /**
     * Base directory (download)
     *
     * @var string
     */
    private $baseDirectory;

    /**
     * Kosit Validator download url
     *
     * @var string
     */
    private $validatorDownloadUrl = 'https://github.com/itplr-kosit/validator/releases/download/v1.5.0/validator-1.5.0-distribution.zip';

    /**
     * Kosit Validator scenarios download url
     *
     * @var string
     */
    private $validatorScenarioDownloadUrl = 'https://github.com/itplr-kosit/validator-configuration-xrechnung/releases/download/release-2025-03-21/validator-configuration-xrechnung_3.0.2_2025-03-21.zip';

    /**
     * The filename of the validation application zip archive
     *
     * @var string
     */
    private $validatorAppZipFilename = 'validator.zip';

    /**
     * The filename of the validation scenario zip archive
     *
     * @var string
     */
    private $validatorScenarioZipFilename = 'validator-configuration.zip';

    /**
     * The java application filename
     *
     * @var string
     */
    private $validatorAppJarFilename = 'validationtool-1.5.0-standalone.jar';

    /**
     * The java application scenario filename
     *
     * @var string
     */
    private $validatorAppScenarioFilename = 'scenarios.xml';

    /**
     * The temporary filename which contains the xml data to validate
     *
     * @var string
     */
    private $fileToValidateFilename = '';

    /**
     * Internal flag which indicates that the cleanup of the base directory is disables
     *
     * @var bool
     */
    private $cleanupBaseDirectoryIsDisabled = false;

    /**
     * Use remote validation (JAVA application is running in daemon mode on a remote host)
     *
     * @var bool
     */
    private $remoteModeEnabled = false;

    /**
     * The remote hostname or -ip
     *
     * @var string
     */
    private $remoteModeHost = '';

    /**
     * The remote host port
     *
     * @var int
     */
    private $remoteModePort = 0;

    /**
     * Constructor
     *
     * @param null|string|ZugferdDocument $document
     */
    public function __construct($document = null)
    {
        $this->baseDirectory = sys_get_temp_dir();
        $this->setDocument($document);
    }

    /**
     * Create a KositValidator-Instance by a given content string
     *
     * @param  string                $document
     * @return ZugferdKositValidator
     */
    public static function fromString(string $document): self
    {
        return new self($document);
    }

    /**
     * Create a KositValidator-Instance by a given ZugferdDocument (ZugferdDocumentReader, ZugferdDocumentBuilder)
     *
     * @param  ZugferdDocument       $zugferdDocument
     * @return ZugferdKositValidator
     */
    public static function fromZugferdDocument(ZugferdDocument $zugferdDocument): self
    {
        return new self($zugferdDocument);
    }

    /**
     * Set the ZugferdDocument instance to validate
     *
     * @param  string|ZugferdDocument $document
     * @return ZugferdKositValidator
     */
    public function setDocument($document): self
    {
        if (!is_string($document) && !($document instanceof ZugferdDocument)) {
            return $this;
        }

        $this->document = $document;

        return $this;
    }

    /**
     * Setup the base directory. In the base directory all files will be downloaded
     * and created
     *
     * @param  string                $newBaseDirectory
     * @return ZugferdKositValidator
     */
    public function setBaseDirectory(string $newBaseDirectory): self
    {
        if (is_dir($newBaseDirectory)) {
            $this->baseDirectory = $newBaseDirectory;
        }

        return $this;
    }

    /**
     * Setup the KOSIT validator application download url
     *
     * @param  string                $newValidatorDownloadUrl
     * @return ZugferdKositValidator
     */
    public function setValidatorDownloadUrl(string $newValidatorDownloadUrl): self
    {
        if (false !== filter_var($newValidatorDownloadUrl, FILTER_VALIDATE_URL)) {
            $this->validatorDownloadUrl = $newValidatorDownloadUrl;
        }

        return $this;
    }

    /**
     * Setup the KOSIT validator scenario download url
     *
     * @param  string                $newValidatorScenarioDownloadUrl
     * @return ZugferdKositValidator
     */
    public function setValidatorScenarioDownloadUrl(string $newValidatorScenarioDownloadUrl): self
    {
        if (false !== filter_var($newValidatorScenarioDownloadUrl, FILTER_VALIDATE_URL)) {
            $this->validatorScenarioDownloadUrl = $newValidatorScenarioDownloadUrl;
        }

        return $this;
    }

    /**
     * Set the filename of the ZIP file which contains the validation application
     *
     * @param  string                $newValidatorAppZipFilename
     * @return ZugferdKositValidator
     */
    public function setValidatorAppZipFilename(string $newValidatorAppZipFilename): self
    {
        $this->validatorAppZipFilename = $newValidatorAppZipFilename;

        return $this;
    }

    /**
     * Set the filename of the ZIP file which contains the validation scenarios
     *
     * @param  string                $newValidatorScenarioZipFilename
     * @return ZugferdKositValidator
     */
    public function setValidatorScenarioZipFilename(string $newValidatorScenarioZipFilename): self
    {
        $this->validatorScenarioZipFilename = $newValidatorScenarioZipFilename;

        return $this;
    }

    /**
     * Set the filename of the applications JAR
     *
     * @param  string                $newValidatorAppJarFilename
     * @return ZugferdKositValidator
     */
    public function setValidatorAppJarFilename(string $newValidatorAppJarFilename): self
    {
        $this->validatorAppJarFilename = $newValidatorAppJarFilename;

        return $this;
    }

    /**
     * Set the filename of the application scenario file
     *
     * @param  string                $newValidatorAppScenarioFilename
     * @return ZugferdKositValidator
     */
    public function setValidatorAppScenarioFilename(string $newValidatorAppScenarioFilename): self
    {
        $this->validatorAppScenarioFilename = $newValidatorAppScenarioFilename;

        return $this;
    }

    /**
     * Disable cleanup base directory
     *
     * @return ZugferdKositValidator
     */
    public function disableCleanup(): self
    {
        $this->cleanupBaseDirectoryIsDisabled = true;

        return $this;
    }

    /**
     * Enable cleanup base directory
     *
     * @return ZugferdKositValidator
     */
    public function enableCleanup(): self
    {
        $this->cleanupBaseDirectoryIsDisabled = false;

        return $this;
    }

    /**
     * Disable the usage of a remote host validation
     *
     * @return ZugferdKositValidator
     */
    public function disableRemoteMode(): self
    {
        $this->remoteModeEnabled = false;

        return $this;
    }

    /**
     * Enable the usage of a remote host validation
     *
     * @return ZugferdKositValidator
     */
    public function enableRemoteMode(): self
    {
        $this->remoteModeEnabled = true;

        return $this;
    }

    /**
     * Set the hostname or the ip of the remote host where the validation application
     * is running in daemon mode
     *
     * @param  string                $remoteModeHost
     * @return ZugferdKositValidator
     */
    public function setRemoteModeHost(string $remoteModeHost): self
    {
        if (StringUtils::stringIsNullOrEmpty($remoteModeHost)) {
            return $this;
        }

        $this->remoteModeHost = $remoteModeHost;

        return $this;
    }

    /**
     * Set the port of the remote host where the validation application
     * is running in daemon mode
     *
     * @param  int                   $remoteModePort
     * @return ZugferdKositValidator
     */
    public function setRemoteModePort(int $remoteModePort): self
    {
        if ($remoteModePort <= 0) {
            return $this;
        }

        $this->remoteModePort = $remoteModePort;

        return $this;
    }

    /**
     * Returns the full remote mode URL
     *
     * @return string
     */
    public function getRemoteModeUrl(): string
    {
        return sprintf('http://%s:%s', $this->remoteModeHost, $this->remoteModePort);
    }

    /**
     * Perform validation
     *
     * @return ZugferdKositValidator
     *
     * @throws RuntimeException
     */
    public function validate(): self
    {
        $this->clearMessageBag();

        $this->validationExecuted = false;

        if (false === $this->checkRequirements()) {
            return $this;
        }

        if (false === $this->downloadRequiredFiles()) {
            $this->cleanupBaseDirectory();

            return $this;
        }

        if (false === $this->unpackRequiredFiles()) {
            $this->cleanupBaseDirectory();

            return $this;
        }

        $this->performValidation();

        $this->cleanupBaseDirectory();

        return $this;
    }

    /**
     * Returns an array of all validation errors
     *
     * @return array<int, string>
     */
    public function getValidationErrors(): array
    {
        return $this->getMessageBagFiltered(self::MSG_TYPE_VALIDATIONERROR);
    }

    /**
     * Returns true if the document was actually validated and __no__ validation
     * errors are present, otherwise false.
     *
     * If the validation application never ran - for example because JAVA is missing,
     * a required file could not be downloaded or the remote host is unreachable - this
     * returns false, because no statement about the document can be made. Use
     * ZugferdKositValidator::hasProcessErrors to tell such an infrastructure failure
     * apart from a document which was really rejected.
     *
     * @return bool
     */
    public function hasNoValidationErrors(): bool
    {
        if (false === $this->validationExecuted) {
            return false;
        }

        return [] === $this->getValidationErrors();
    }

    /**
     * Returns true if validation errors are present otherwise false
     *
     * @return bool
     */
    public function hasValidationErrors(): bool
    {
        return !$this->hasNoValidationErrors();
    }

    /**
     * Returns an array of all validation warnings
     *
     * @return array<int, string>
     */
    public function getValidationWarnings(): array
    {
        return $this->getMessageBagFiltered(self::MSG_TYPE_VALIDATIONWARNING);
    }

    /**
     * Returns true if __no__ validation warnings are present otherwise false
     *
     * @return bool
     */
    public function hasNoValidationWarnings(): bool
    {
        return [] === $this->getValidationWarnings();
    }

    /**
     * Returns true if validation warnings are present otherwise false
     *
     * @return bool
     */
    public function hasValidationWarnings(): bool
    {
        return !$this->hasNoValidationWarnings();
    }

    /**
     * Returns an array of all validation information
     *
     * @return array<int, string>
     */
    public function getValidationInformation(): array
    {
        return $this->getMessageBagFiltered(self::MSG_TYPE_VALIDATIONINFORMATION);
    }

    /**
     * Returns true if __no__ validation information are present otherwise false
     *
     * @return bool
     */
    public function hasNoValidationInformation(): bool
    {
        return [] === $this->getValidationInformation();
    }

    /**
     * Returns true if validation Information are present otherwise false
     *
     * @return bool
     */
    public function hasValidationInformation(): bool
    {
        return !$this->hasNoValidationInformation();
    }

    /**
     * Return an array of all internal errors (such as download error or system exceptions)
     *
     * @return array<int, string>
     */
    public function getProcessErrors(): array
    {
        return $this->getMessageBagFiltered(self::MSG_TYPE_INTERNALERROR);
    }

    /**
     * Returns true if there are __no__ system errors (e.g. exceptions before the validation app was called)
     *
     * @return bool
     */
    public function hasNoProcessErrors(): bool
    {
        return [] === $this->getProcessErrors();
    }

    /**
     * Returns true if there are any system errors (e.g. exceptions before the validation app was called)
     *
     * @return bool
     */
    public function hasProcessErrors(): bool
    {
        return !$this->hasNoProcessErrors();
    }

    /**
     * Returns an array of all messages from process system (calling external applications)
     *
     * @return array<int, string>
     */
    public function getProcessOutput(): array
    {
        return $this->getMessageBagFiltered(self::MSG_TYPE_PROCESSOUTPUT);
    }

    /**
     * Internal get the content of the document
     *
     * @return string
     *
     * @throws RuntimeException
     */
    private function getDocumentContent(): string
    {
        if (is_string($this->document)) {
            return $this->document;
        }

        return $this->document->serializeAsXml();
    }

    /**
     * Internal get (and create) the directory for downloads and file creation
     *
     * @return string
     */
    private function resolveBaseDirectory(): string
    {
        $baseDirectorySuffix = md5($this->validatorDownloadUrl . $this->validatorScenarioDownloadUrl);

        $baseDirectory = PathUtils::combinePathWithPath($this->baseDirectory, sprintf('kositvalidator-%s', $baseDirectorySuffix));

        if (!is_dir($baseDirectory)) {
            @mkdir($baseDirectory, 0700);
        }

        return $baseDirectory;
    }

    /**
     * Get the full filename of the archive to download which contains the Java validation application
     *
     * @return string
     */
    private function resolveAppZipFilename(): string
    {
        return PathUtils::combinePathWithFile($this->resolveBaseDirectory(), $this->validatorAppZipFilename);
    }

    /**
     * Get the full filename of the archive to download which contains the Java validation application scenarios
     *
     * @return string
     */
    private function resolveScenatioZipFilename(): string
    {
        return PathUtils::combinePathWithFile($this->resolveBaseDirectory(), $this->validatorScenarioZipFilename);
    }

    /**
     * Get the full filename of the validator application jar file
     *
     * @return string
     */
    private function resolveAppJarFilename(): string
    {
        return PathUtils::combineAllPaths($this->resolveBaseDirectory(), $this->validatorAppJarFilename);
    }

    /**
     * Get the full filename of the validator application scenario file
     *
     * @return string
     */
    private function resolveAppScenarioFilename(): string
    {
        return PathUtils::combinePathWithFile($this->resolveBaseDirectory(), $this->validatorAppScenarioFilename);
    }

    /**
     * Reset the internal filename where data of the PDF to validate are stored
     *
     * @return void
     */
    private function resetFileToValidateFilename(): void
    {
        $this->fileToValidateFilename = '';
    }

    /**
     * Get the full filename which contains the PDF to validate
     *
     * @return string
     */
    private function resolveFileToValidateFilename(): string
    {
        if (StringUtils::stringIsNullOrEmpty($this->fileToValidateFilename)) {
            $this->fileToValidateFilename = PathUtils::combinePathWithFile($this->resolveBaseDirectory(), sprintf('filetovalidate-%s-%s.xml', uniqid(), uniqid()));
        }

        return $this->fileToValidateFilename;
    }

    /**
     * Clear the internal error bag
     *
     * @return void
     */
    private function clearMessageBag(): void
    {
        $this->messageBag = [];
    }

    /**
     * Add message to error bag
     *
     * @param  string|Throwable $error
     * @return void
     */
    private function addToMessageBag($error, string $messageType = ''): void
    {
        $messageType = StringUtils::stringIsNullOrEmpty($messageType) ? self::MSG_TYPE_INTERNALERROR : $messageType;

        if (is_string($error)) {
            $this->messageBag[] = ['type' => $messageType, 'message' => $error];
        } elseif ($error instanceof Throwable) {
            $this->messageBag[] = ['type' => $messageType, 'message' => $error->getMessage()];
        }
    }

    /**
     * Get messages from messagebag filtered by message type
     *
     * @param  string             $messageType
     * @return array<int, string>
     */
    private function getMessageBagFiltered(string $messageType): array
    {
        return array_map(
            static function ($data) {
                return $data['message'];
            },
            array_filter(
                $this->messageBag,
                static function ($data) use ($messageType) {
                    return $data['type'] === $messageType;
                }
            )
        );
    }

    /**
     * Check Requirements
     *
     * @return bool
     */
    private function checkRequirements(): bool
    {
        if (false === $this->checkRequirementsGeneral()) {
            return false;
        }

        if (true === $this->remoteModeEnabled) {
            return $this->checkRequirementsRemote();
        }

        return $this->checkRequirementsLocal();
    }

    /**
     * CHeck general requirements (common for local and remote validation)
     *
     * @return bool
     */
    private function checkRequirementsGeneral(): bool
    {
        if (is_null($this->document)) {
            $this->addToMessageBag('You must specify an instance of the ZugferdDocument class');

            return false;
        }

        return true;
    }

    /**
     * CHeck requirements for usage on a local installation
     *
     * @return bool
     */
    private function checkRequirementsLocal(): bool
    {
        if (true === $this->remoteModeEnabled) {
            return true;
        }

        if (!extension_loaded('zip')) {
            $this->addToMessageBag('ZIP extension not installed');

            return false;
        }

        $executableFinder = new ExecutableFinder();

        if (is_null($executableFinder->find('java'))) {
            $this->addToMessageBag('JAVA not installed on this machine');

            return false;
        }

        return true;
    }

    /**
     * CHeck requirements for usage on a remote host which is running the application
     * in daemon mode
     *
     * @return bool
     */
    private function checkRequirementsRemote(): bool
    {
        if (true !== $this->remoteModeEnabled) {
            return true;
        }

        if (!extension_loaded('curl')) {
            $this->addToMessageBag('PHP-Curl not installed or activated');

            return false;
        }

        if (StringUtils::stringIsNullOrEmpty($this->remoteModeHost)) {
            $this->addToMessageBag("You must specify the hostname or it's IP where the Validator is running in daemon mode");

            return false;
        }

        if ($this->remoteModePort <= 0) {
            $this->addToMessageBag('You must specify the port of the host where the Validator is running in daemon mode');

            return false;
        }

        $httpConnection = curl_init($this->getRemoteModeUrl() . '/server/health');

        curl_setopt($httpConnection, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($httpConnection, CURLOPT_HEADER, true);
        curl_setopt($httpConnection, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($httpConnection, CURLOPT_ENCODING, '');
        curl_setopt($httpConnection, CURLOPT_AUTOREFERER, true);
        curl_setopt($httpConnection, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($httpConnection, CURLOPT_TIMEOUT, 120);

        $response = curl_exec($httpConnection);

        if (false === $response) {
            $this->addToMessageBag('Failed to connect to the host where the Validator is running in daemon mode');
            $this->addToMessageBag(curl_error($httpConnection));

            return false;
        }

        $responseStatusCode = curl_getinfo($httpConnection, CURLINFO_HTTP_CODE);
        $responseError = curl_error($httpConnection);

        unset($httpConnection);

        if (($responseStatusCode < 200) || ($responseStatusCode >= 400)) {
            $this->addToMessageBag('Failed to connect to the host where the Validator is running in daemon mode');
            $this->addToMessageBag($responseError);

            return false;
        }

        return true;
    }

    /**
     * Download required files
     *
     * @return bool
     */
    private function downloadRequiredFiles(): bool
    {
        if (true === $this->remoteModeEnabled) {
            return true;
        }

        if (!$this->runFileDownload($this->validatorDownloadUrl, $this->resolveAppZipFilename())) {
            $this->addToMessageBag(sprintf('Unable to download from %s containing the JAVA-Application', $this->validatorDownloadUrl));

            return false;
        }

        if (!$this->runFileDownload($this->validatorScenarioDownloadUrl, $this->resolveScenatioZipFilename())) {
            $this->addToMessageBag(sprintf('Unable to download from %s containing the validation scenarios', $this->validatorScenarioDownloadUrl));

            return false;
        }

        return true;
    }

    /**
     * Unpack required files
     *
     * @return bool
     */
    private function unpackRequiredFiles(): bool
    {
        if (true === $this->remoteModeEnabled) {
            return true;
        }

        $validatorAppFile = $this->resolveAppZipFilename();
        $validatorScenarioFile = $this->resolveScenatioZipFilename();

        if (!$this->unpackRequiredFile($validatorAppFile)) {
            $this->addToMessageBag(sprintf('Unable to unpack archive %s containing the JAVA-Application', $validatorAppFile));

            return false;
        }

        if (!$this->unpackRequiredFile($validatorScenarioFile)) {
            $this->addToMessageBag(sprintf('Unable to unpack archive %s containing the validation scenarios', $validatorScenarioFile));

            return false;
        }

        return true;
    }

    /**
     * Unpack single required file
     *
     * @param  string $filename
     * @return bool
     */
    private function unpackRequiredFile(string $filename): bool
    {
        if (true === $this->remoteModeEnabled) {
            return true;
        }

        $zipArchive = new ZipArchive();

        if (true !== $zipArchive->open($filename)) {
            $this->addToMessageBag(sprintf('Failed to open ZIP archive %s', $filename));

            return false;
        }

        $numFilesExists = 0;

        for ($i = 0; $i < $zipArchive->numFiles; ++$i) {
            $zipStat = $zipArchive->statIndex($i);
            $realfilename = PathUtils::combinePathWithFile($this->resolveBaseDirectory(), $zipStat['name']);

            if (file_exists($realfilename)) {
                ++$numFilesExists;
            }
        }

        if ($numFilesExists === $zipArchive->numFiles) {
            return true;
        }

        if (!$zipArchive->extractTo($this->resolveBaseDirectory())) {
            $zipArchive->close();
            $this->addToMessageBag(sprintf('Failed to extract ZIP archive %s', $filename));

            return false;
        }

        $zipArchive->close();

        return true;
    }

    /**
     * Runs the validator java application
     *
     * @return bool
     *
     * @throws RuntimeException
     */
    private function performValidation(): bool
    {
        if (true === $this->remoteModeEnabled) {
            return $this->performValidationRemote();
        }

        return $this->performValidationLocal();
    }

    /**
     * Runs the validator java application locally
     *
     * @return bool
     *
     * @throws RuntimeException
     */
    private function performValidationLocal(): bool
    {
        if (true === $this->remoteModeEnabled) {
            return true;
        }

        $this->resetFileToValidateFilename();

        if (false === file_put_contents($this->resolveFileToValidateFilename(), $this->getDocumentContent())) {
            $this->addToMessageBag('Cannot create temporary file which contains the XML to validate');

            return false;
        }

        $applicationOptions = [
            'java',
            '-jar',
            $this->resolveAppJarFilename(),
            '-r',
            $this->resolveBaseDirectory(),
            '-s',
            $this->resolveAppScenarioFilename(),
            $this->resolveFileToValidateFilename(),
        ];

        $validationApplicationSucceeded = $this->runValidationApplication($applicationOptions, $this->resolveBaseDirectory());

        // The validation application was invoked and returned a verdict. Every unsuccessful
        // outcome of runValidationApplication already added a validation error to the message bag

        $this->validationExecuted = true;

        if (!$validationApplicationSucceeded) {
            $this->parseValidatorXmlReportByFile();

            return false;
        }

        return true;
    }

    /**
     * Runs the validator java application on the remote host
     *
     * @return bool
     *
     * @throws RuntimeException
     */
    private function performValidationRemote(): bool
    {
        if (true !== $this->remoteModeEnabled) {
            return true;
        }

        $httpConnection = curl_init($this->getRemoteModeUrl());

        curl_setopt($httpConnection, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($httpConnection, CURLOPT_HEADER, true);
        curl_setopt($httpConnection, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($httpConnection, CURLOPT_ENCODING, '');
        curl_setopt($httpConnection, CURLOPT_AUTOREFERER, true);
        curl_setopt($httpConnection, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($httpConnection, CURLOPT_TIMEOUT, 120);
        curl_setopt($httpConnection, CURLOPT_POST, true);
        curl_setopt($httpConnection, CURLOPT_POSTFIELDS, $this->getDocumentContent());
        curl_setopt($httpConnection, CURLOPT_HTTPHEADER, ['Content-Type: application/xml']);
        curl_setopt($httpConnection, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);

        $response = curl_exec($httpConnection);

        if (false === $response) {
            $this->addToMessageBag('Failed to connect to the host where the Validator is running in daemon mode');
            $this->addToMessageBag(curl_error($httpConnection));

            return false;
        }

        $responseStatusCode = curl_getinfo($httpConnection, CURLINFO_HTTP_CODE);

        unset($httpConnection);

        if (200 === $responseStatusCode) {
            $this->validationExecuted = true;

            return true;
        }

        if (406 !== $responseStatusCode) {
            $this->addToMessageBag(sprintf('Unexpected HTTP status code: %s', $responseStatusCode));

            return false;
        }

        if (preg_match('/<\?xml.*?\?>.*<\/.+>/s', $response, $matches)) {
            $this->parseValidatorXmlReportByContent($matches[0]);
        }

        if ([] === $this->getValidationErrors()) {
            $this->addToMessageBag('The document was rejected by the validator', self::MSG_TYPE_VALIDATIONERROR);
        }

        $this->validationExecuted = true;

        return false;
    }

    /**
     * Parses the XML report from the validation app (JAVA application) and put errors
     * to messagebag
     *
     * @return void
     */
    private function parseValidatorXmlReportByFile(): void
    {
        $reportFilename
            = PathUtils::combinePathWithFile(
                $this->resolveBaseDirectory(),
                FileUtils::getFilenameWithoutExtension($this->resolveFileToValidateFilename()) . '-report.xml'
            );

        if (!file_exists($reportFilename)) {
            return;
        }

        $domDocument = new DOMDocument();
        $domDocument->load($reportFilename);

        $this->parseValidatorXmlReportByDomDocument($domDocument);
    }

    /**
     * Parses the XML content string containing the response from the validation app (JAVA application) and put errors
     * to messagebag
     *
     * @param  string $xmlContent
     * @return void
     */
    private function parseValidatorXmlReportByContent(string $xmlContent): void
    {
        if (StringUtils::stringIsNullOrEmpty($xmlContent)) {
            return;
        }

        $domDocument = new DOMDocument();
        $domDocument->loadXML($xmlContent);

        $this->parseValidatorXmlReportByDomDocument($domDocument);
    }

    /**
     * Parses the XML DOMDocument containing the response from the validation app (JAVA application) and put errors
     * to messagebag
     *
     * @param  DOMDocument $domDocument
     * @return void
     */
    private function parseValidatorXmlReportByDomDocument(DOMDocument $domDocument): void
    {
        $domXPath = new DOMXPath($domDocument);

        $messageTypeMaps = [
            self::MSG_TYPE_VALIDATIONERROR => 'error',
            self::MSG_TYPE_VALIDATIONWARNING => 'warning',
            self::MSG_TYPE_VALIDATIONINFORMATION => 'information',
        ];

        $resultAreas = [
            'val-xsd',
            'val-sch.1',
            'val-xml',
        ];

        foreach ($resultAreas as $resultArea) {
            $queryResult = $domXPath->query(sprintf("//rep:report/rep:scenarioMatched/rep:validationStepResult[@id='%s']/s:resource/s:name", $resultArea));
            $resourceNameNode = false === $queryResult ? null : $queryResult->item(0);
            $resourceName = null !== $resourceNameNode && null !== $resourceNameNode->nodeValue ? $resourceNameNode->nodeValue : $resultArea;
            foreach ($messageTypeMaps as $messageType => $reportMessageType) {
                $queryResult = $domXPath->query(sprintf("//rep:report/rep:scenarioMatched/rep:validationStepResult[@id='%s']/rep:message[@level='%s']", $resultArea, $reportMessageType));

                if (false === $queryResult) {
                    continue;
                }

                foreach ($queryResult as $queryItem) {
                    $this->addToMessageBag(sprintf('%s: %s', $resourceName, $queryItem->nodeValue), $messageType);
                }
            }
        }
    }

    /**
     * Cleanup downloads and created files
     *
     * @return void
     */
    private function cleanupBaseDirectory(): void
    {
        if (true === $this->remoteModeEnabled) {
            return;
        }

        if (true === $this->cleanupBaseDirectoryIsDisabled) {
            return;
        }

        if (!is_dir($this->resolveBaseDirectory())) {
            return;
        }

        $this->cleanupBaseDirectoryInternal($this->resolveBaseDirectory());
    }

    /**
     * Helper method for removeBaseDirectory
     *
     * @param  string $directoryToRemove
     * @return void
     */
    private function cleanupBaseDirectoryInternal(string $directoryToRemove): void
    {
        if (true === $this->remoteModeEnabled) {
            return;
        }

        if (!is_dir($directoryToRemove)) {
            return;
        }

        $objects = @scandir($directoryToRemove);

        if (false === $objects) {
            $this->addToMessageBag(sprintf('Unable to read the contents of directory %s', $directoryToRemove));

            return;
        }

        foreach ($objects as $object) {
            if ('.' !== $object && '..' !== $object) {
                $fullFilename = PathUtils::combinePathWithFile($directoryToRemove, $object);

                if (is_dir($fullFilename) && !is_link($fullFilename)) {
                    $this->cleanupBaseDirectoryInternal($fullFilename);
                } else {
                    unlink($fullFilename);
                }
            }
        }

        rmdir($directoryToRemove);
    }

    /**
     * Runs a process. If the process runned successfully this method
     * returns true, otherwise false
     *
     * @param  array<int, string> $command
     * @param  string             $workingdirectory
     * @return bool
     */
    private function runValidationApplication(array $command, string $workingdirectory): bool
    {
        try {
            $process = new Process($command);
            $process->setTimeout(0.0);
            $process->setWorkingDirectory($workingdirectory);
            $process->run();

            foreach (preg_split("/\r\n|\n|\r/", $process->getOutput()) as $outputLine) {
                $this->addToMessageBag($outputLine, self::MSG_TYPE_PROCESSOUTPUT);
            }

            if (!$process->isSuccessful()) {
                if (-1 === $process->getExitCode()) {
                    $this->addToMessageBag('Parsing error. The commandline arguments specified are incorrect', self::MSG_TYPE_VALIDATIONERROR);
                }

                if (-2 === $process->getExitCode()) {
                    $this->addToMessageBag('Configuration error. There is an error loading the configuration and/or validation targets', self::MSG_TYPE_VALIDATIONERROR);
                }

                if ($process->getExitCode() > 0) {
                    $this->addToMessageBag('Validation error. One ore more files were rejected', self::MSG_TYPE_VALIDATIONERROR);
                }

                return false;
            }
        } catch (Throwable $throwable) {
            $this->addToMessageBag($throwable, self::MSG_TYPE_VALIDATIONERROR);

            return false;
        }

        return true;
    }

    /**
     * Run a file download.
     *
     * @param  string $url
     * @param  string $toFilePath
     * @param  bool   $forceOverwrite
     * @return bool
     */
    private function runFileDownload(string $url, string $toFilePath, bool $forceOverwrite = false): bool
    {
        if (file_exists($toFilePath) && !$forceOverwrite) {
            return true;
        }

        $fileContent = @file_get_contents($url);

        if (false === $fileContent || false === @file_put_contents($toFilePath, $fileContent)) {
            $this->addToMessageBag('Unable to download file from ' . $url);

            return false;
        }

        return true;
    }
}
