<?php

namespace App\Services\Documents\Extraction;

use App\Exceptions\DocumentExtractionException;
use XMLReader;
use ZipArchive;

/**
 * Đọc an toàn các phần XML bên trong tệp Office (DOCX/PPTX là ZIP):
 *  - giới hạn số mục trong ZIP và tổng dung lượng giải nén (chống zip bomb);
 *  - đọc XML dạng luồng bằng XMLReader (không nạp cả cây DOM), không tải tài nguyên mạng,
 *    không thay thế entity; libxml2 tự từ chối text node > 10 MB;
 *  - giới hạn số node duyệt được (phòng khi ZIP khai báo sai kích thước) và kiểm tra hạn thời gian.
 *
 * Dùng XMLReader::fromStream() (có từ PHP 8.4; dự án yêu cầu PHP >= 8.4.1 theo platform check của Composer).
 * Nhánh dự phòng XMLReader::open() với wrapper "zip://" chỉ là lớp phòng thủ khi môi trường thiếu phương thức
 * này – cùng là đọc luồng, cùng cờ LIBXML_NONET; KHÔNG có nghĩa dự án hỗ trợ PHP 8.3.
 */
final class OfficeArchive
{
    /**
     * null = tự nhận biết theo phiên bản PHP. Chỉ kiểm thử mới gán giá trị để chạy nhánh dự phòng.
     *
     * @internal
     */
    public static ?bool $streamReaderAvailable = null;

    private const DEADLINE_CHECK_INTERVAL = 4096;

    private int $nodesRead = 0;

    private function __construct(
        private readonly ZipArchive $zip,
        private readonly string $path,
        private readonly int $maxUncompressedBytes,
        private readonly int $maxNodes,
        private readonly ?ExtractionDeadline $deadline,
    ) {}

    public static function open(string $path, ?ExtractionDeadline $deadline = null): self
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw DocumentExtractionException::corrupted();
        }

        if ($zip->numFiles > (int) config('documents.extraction.office_max_entries')) {
            $zip->close();
            throw DocumentExtractionException::archiveTooLarge();
        }

        return new self(
            $zip,
            $path,
            (int) config('documents.extraction.office_max_uncompressed_bytes'),
            (int) config('documents.extraction.office_max_xml_nodes'),
            $deadline,
        );
    }

    public function has(string $name): bool
    {
        return $this->zip->locateName($name) !== false;
    }

    /**
     * @return list<string>
     */
    public function entryNames(): array
    {
        $names = [];
        for ($index = 0; $index < $this->zip->numFiles; $index++) {
            $name = $this->zip->getNameIndex($index);
            if ($name !== false) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Kiểm tra tổng dung lượng giải nén (theo khai báo trong ZIP) trước khi đọc.
     *
     * @param  list<string>  $names
     */
    public function assertWithinLimit(array $names): void
    {
        $total = 0;
        foreach ($names as $name) {
            $stat = $this->zip->statName($name);
            if ($stat === false) {
                throw DocumentExtractionException::corrupted();
            }
            $total += (int) $stat['size'];
            if ($total > $this->maxUncompressedBytes) {
                throw DocumentExtractionException::archiveTooLarge();
            }
        }
    }

    /**
     * Duyệt một phần XML; $visitor nhận XMLReader ở mỗi node và trả về false để dừng sớm.
     *
     * @param  callable(XMLReader): bool  $visitor
     */
    public function walk(string $name, callable $visitor): void
    {
        $stream = null;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            if (self::$streamReaderAvailable ?? method_exists(XMLReader::class, 'fromStream')) {
                $stream = $this->zip->getStream($name);
                if ($stream === false) {
                    throw DocumentExtractionException::corrupted();
                }
                $reader = XMLReader::fromStream($stream, null, LIBXML_NONET);
            } else {
                $reader = $this->openWithZipWrapper($name);
            }

            $stoppedEarly = false;
            while ($reader->read()) {
                if (++$this->nodesRead > $this->maxNodes) {
                    throw DocumentExtractionException::archiveTooLarge();
                }
                if ($this->nodesRead % self::DEADLINE_CHECK_INTERVAL === 0) {
                    $this->deadline?->check();
                }
                if ($visitor($reader) === false) {
                    $stoppedEarly = true;
                    break;
                }
            }

            $error = libxml_get_last_error();
            if (! $stoppedEarly && $error !== false && $error->level >= LIBXML_ERR_ERROR) {
                throw DocumentExtractionException::corrupted();
            }

            $reader->close();
        } catch (DocumentExtractionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw DocumentExtractionException::corrupted($exception);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Dự phòng khi không có XMLReader::fromStream(): đọc luồng qua wrapper zip:// (mục ZIP đã được kiểm tra
     * tồn tại/kích thước).
     */
    private function openWithZipWrapper(string $name): XMLReader
    {
        if (! $this->has($name)) {
            throw DocumentExtractionException::corrupted();
        }

        $reader = new XMLReader;
        $uri = 'zip://'.str_replace('\\', '/', $this->path).'#'.$name;
        if (@$reader->open($uri, null, LIBXML_NONET) !== true) {
            throw DocumentExtractionException::corrupted();
        }

        return $reader;
    }

    public function close(): void
    {
        $this->zip->close();
    }
}
