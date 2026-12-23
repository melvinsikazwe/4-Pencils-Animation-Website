<?php
declare(strict_types=1);


if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

//Connect to the database.
require __DIR__ . '/config/database.php';

//Collect form information.
$firstname = trim($_POST['firstname'] ?? '');
$lastname = trim($_POST['lastname'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$email = trim($_POST['email'] ?? '');

$organizationName = trim($_POST['organizationName'] ?? '');
$description = trim($_POST['Description'] ?? '');

$contactMethod = trim($_POST['PreferredContactMethod'] ?? '');
$services = $_POST['service'] ?? []; //array service
$agreed = isset($_POST['agreed']); // check  agreed

//Validate the required information.
if (
    $firstname === '' ||
    $lastname === '' ||
    $phone === '' ||
    $email === '' ||
    !$agreed
) {
    http_response_code(422);
    exit('Please complete all required fields.');
}

//Validate email and field lengths.
if (
    mb_strlen($firstname) > 100 ||
    mb_strlen($lastname) > 100 ||
    strlen($phone) > 30 ||
    mb_strlen($email) > 254 ||
    mb_strlen($organizationName) > 150 ||
    mb_strlen($description) > 5000 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    http_response_code(422);
    exit('Please check your submitted information.');
}

//Validate contact method.
$allowedContactMethods = [
    'Email',
    'WhatsApp',
    'Phone'
];

if (!in_array($contactMethod, $allowedContactMethods, true)) {
    http_response_code(422);
    exit('Please select a valid contact method.');
}

//Validate selected services.
$allowedServices = [
    '3D Animation',
    '2D Animation',
    'Motion Graphic',
    'illustrations',
    'Video Editing',
    'character Design'
];

if (!is_array($services)) {
    http_response_code(422);
    exit('Invalid service selection.');
}

foreach ($services as $service) {
    if (
        !is_string($service) ||
        !in_array($service, $allowedServices, true)
    ) {
        http_response_code(422);
        exit('Invalid service selection.');
    }
}



//Prepare the upload directory.
$uploadDirectory = __DIR__ . '/uploads/inquiries/';

if (!is_dir($uploadDirectory)) {
    http_response_code(500);
    exit('Upload directory is unavailable.');
}

// Read and validate uploaded files.
$files = $_FILES['file'] ?? null;
$validFiles = [];

$allowedMimeTypes = [
    'image/png' => 'png',
    'image/jpeg' => 'jpg',
    'application/pdf' => 'pdf',
    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx'
];

if ($files !== null) {

    if (!isset($files['name']) || !is_array($files['name'])) {
        http_response_code(422);
        exit('Invalid file submission.');
    }

    if (count($files['name']) > 3) {
        http_response_code(422);
        exit('You can upload a maximum of 3 files.');
    }

    $fileCount = count($files['name']);
    $finfo = new finfo(FILEINFO_MIME_TYPE);

    for ($i = 0; $i < $fileCount; $i++) {

        if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }

        if ($files['error'][$i] !== UPLOAD_ERR_OK) {
            http_response_code(422);
            exit('A file could not be uploaded.');
        }

        if ($files['size'][$i] > 5 * 1024 * 1024) {
            http_response_code(422);
            exit('Each file must be 5MB or smaller.');
        }

        $mimeType = $finfo->file($files['tmp_name'][$i]);

        if (!isset($allowedMimeTypes[$mimeType])) {
            http_response_code(422);
            exit('One of the uploaded file types is not allowed.');
        }

        $validFiles[] = [
            'temporary_name' => $files['tmp_name'][$i],
            'original_name' => basename($files['name'][$i]),
            'mime_type' => $mimeType,
            'extension' => $allowedMimeTypes[$mimeType],
            'size' => $files['size'][$i]
        ];
    }
}

//Save the inquiry and its files.
$movedFiles = [];

try {

    $conn->beginTransaction();

    $sql = "
        INSERT INTO inquiries (
            firstname,lastname,phone,email, 
            organizationName,Description,
            PreferredContactMethod,agreedToContact
        )
        VALUES (
            :firstname,:lastname,:phone,:email,
            :organizationName,:description,
            :contactMethod,:agreed
        )
    ";

    $stmt = $conn->prepare($sql);

    $stmt->execute([
        'firstname' => $firstname,
        'lastname' => $lastname,
        'phone' => $phone,
        'email' => $email,
        'organizationName' => $organizationName ?: null,
        'description' => $description ?: null,
        'contactMethod' => $contactMethod,
        'agreed' => 1
    ]);

    // Get the ID saved.
    $inquiryId = (int) $conn->lastInsertId();

    // Prepare SQL inserting selected services.
    $serviceSql = "
        INSERT INTO inquiry_services (
            inquiry_id,
            service_name
        )
        VALUES (
            :inquiry_id,
            :service_name
        )
    ";

$serviceStmt = $conn->prepare($serviceSql);

// Save each service separately.
foreach ($services as $service) {

    $serviceStmt->execute([
        'inquiry_id' => $inquiryId,
        'service_name' => $service
    ]);
}



    // Prepare the SQL for saving file information.
    $fileSql = "
        INSERT INTO inquiry_files (
            inquiry_id,
            original_name,
            stored_name,
            mime_type,
            file_size
        )
        VALUES (
            :inquiry_id,
            :original_name,
            :stored_name,
            :mime_type,
            :file_size
        )
    ";

    $fileStmt = $conn->prepare($fileSql);

    foreach ($validFiles as $file) {

        // Generate filename.
        $storedName = bin2hex(random_bytes(16))
                    . '.' . $file['extension'];

        $destination = $uploadDirectory . $storedName;

        if (!move_uploaded_file(
            $file['temporary_name'],
            $destination
        )) {
            throw new RuntimeException('File could not be saved.');
        }

        $movedFiles[] = $destination;

        $fileStmt->execute([
            'inquiry_id' => $inquiryId,
            'original_name' => $file['original_name'],
            'stored_name' => $storedName,
            'mime_type' => $file['mime_type'],
            'file_size' => $file['size']
        ]);
    }

    
    $conn->commit(); // Save database changes.

    echo 'Thank you! Your inquiry has been received.';

} catch (Throwable $e) {

    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    // Remove file if the database operation fails.
    foreach ($movedFiles as $filePath) {
        if (is_file($filePath)) {
            unlink($filePath);
        }
    }

    error_log($e->getMessage());

    http_response_code(500);
    exit('We could not process your inquiry. Please try again later.');
}
