<?php

function storeLessonUploads(array $files): array
{
    $names = $files['name'] ?? [];
    if (!is_array($names)) {
        throw new RuntimeException('Invalid lesson file upload data.');
    }

    $uploadDir = dirname(__DIR__) . '/uploads/lessons';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Unable to create the lesson upload directory.');
    }

    $maxFileSize = 50 * 1024 * 1024;
    $storedFiles = [];

    try {
        foreach ($names as $key => $name) {
            if ($name === '') {
                continue;
            }

            $originalName = basename(str_replace('\\', '/', (string)$name));
            $fileError = (int)($files['error'][$key] ?? UPLOAD_ERR_NO_FILE);
            if ($fileError !== UPLOAD_ERR_OK) {
                if ($fileError === UPLOAD_ERR_INI_SIZE || $fileError === UPLOAD_ERR_FORM_SIZE) {
                    throw new RuntimeException('File "' . $originalName . '" exceeds the 50MB upload limit.');
                }
                throw new RuntimeException('Upload failed for "' . $originalName . '" (error ' . $fileError . ').');
            }

            $fileSize = (int)($files['size'][$key] ?? 0);
            if ($fileSize > $maxFileSize) {
                throw new RuntimeException('File "' . $originalName . '" exceeds the 50MB limit.');
            }

            $temporaryPath = $files['tmp_name'][$key] ?? '';
            if ($temporaryPath === '') {
                throw new RuntimeException('Temporary upload file is missing for "' . $originalName . '".');
            }

            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            $fileType = $extension === '' ? 'file' : substr($extension, 0, 50);
            $storedName = bin2hex(random_bytes(16));
            $destination = $uploadDir . '/' . $storedName;

            if (!move_uploaded_file($temporaryPath, $destination)) {
                throw new RuntimeException('Failed to store "' . $originalName . '". Please try again.');
            }

            $storedFiles[] = [
                'original_name' => $originalName,
                'path' => 'uploads/lessons/' . $storedName,
                'size' => $fileSize,
                'type' => $fileType,
                'absolute_path' => $destination,
            ];
        }
    } catch (Throwable $e) {
        foreach ($storedFiles as $storedFile) {
            if (is_file($storedFile['absolute_path']) && !unlink($storedFile['absolute_path'])) {
                error_log('Unable to remove incomplete lesson upload: ' . $storedFile['absolute_path']);
            }
        }
        throw $e;
    }

    return $storedFiles;
}
