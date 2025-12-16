<?php

// =========================================================================
// Configuration and Database Connection (NO CHANGES HERE)
// =========================================================================

session_start();

define('DB_SERVER', 'localhost');
define('DB_USERNAME', 'root');
define('DB_PASSWORD', 'root');
define('DB_NAME', 'vet_clinic');

$conn = new mysqli(DB_SERVER, DB_USERNAME, DB_PASSWORD, DB_NAME);

if ($conn->connect_error) {
    die("ERROR: Could not connect. " . $conn->connect_error);
}

// Check for successful insertion flag passed via GET
$insert_success = isset($_GET['success']) && $_GET['success'] === 'true';



// =========================================================================
// 0. DUMMY DATA SETUP, SORT PARAMETER & MEDICINE FETCH (NO CHANGES HERE)
// =========================================================================

if (!isset($_SESSION['vetID'])) {
    $_SESSION['vetID'] = 'V001'; 
}
$currentVetID = $_SESSION['vetID'];
// The currentApptID is set here. Change this value in the URL to test different appointments.
$currentApptID = $_GET['appt_id'] ?? 'A006'; 

// --- Handle Sort Parameter ---
$sort_by = $_GET['sort'] ?? 'date_desc'; // Default sort is newest date first

$order_clause = match ($sort_by) {
    'id_asc' => 'CAST(SUBSTRING(treatmentID, 2) AS UNSIGNED) ASC',
    'id_desc' => 'CAST(SUBSTRING(treatmentID, 2) AS UNSIGNED) DESC',
    'date_asc' => 'treatmentDate ASC, CAST(SUBSTRING(treatmentID, 2) AS UNSIGNED) ASC',
    default => 'treatmentDate DESC, CAST(SUBSTRING(treatmentID, 2) AS UNSIGNED) DESC', // Default: date_desc
};

// Helper Function: Fetch all available medicines for the dropdown
$medicine_options = [];
// ❗ FIX: Removed the stock filter to ensure the list is always populated for selection
$sql_get_medicines = "SELECT medicineID, medicineName, unitPrice FROM MEDICINE ORDER BY medicineName ASC";
$result_medicines = $conn->query($sql_get_medicines);

if ($result_medicines && $result_medicines->num_rows > 0) {
    while ($row = $result_medicines->fetch_assoc()) {
        $medicine_options[] = $row;
    }
}

// =========================================================================
// 1. GENERATE NEXT TREATMENT ID (Initial Load / After Redirect) (NO CHANGES HERE)
// =========================================================================

$nextTreatmentID = "T001"; // Default starting value

// 1. Check the session first (for guaranteed increase after successful submit)
if (isset($_SESSION['nextTreatmentID'])) {
    $nextTreatmentID = $_SESSION['nextTreatmentID'];
    unset($_SESSION['nextTreatmentID']); // Clear it after use
} else {
    // 2. FALLBACK: Query the database using the robust MAX() function
    $sql_get_last = "SELECT CONCAT('T', LPAD(MAX(CAST(SUBSTRING(treatmentID, 2) AS UNSIGNED)), 3, '0')) AS lastID FROM TREATMENT";
    
    $result_last = $conn->query($sql_get_last);

   if ($result_last && $result_last->num_rows > 0) {
        $row = $result_last->fetch_assoc();
        $lastID = $row['lastID'];
        
        // Final Calculation
        if (!empty($lastID) && preg_match('/(\d+)/', $lastID, $matches)) {
            $number = intval($matches[0]);
            $number++;
            $nextTreatmentID = "T" . str_pad($number, 3, "0", STR_PAD_LEFT);
        }
    }
}

// =========================================================================
// 2. HANDLE FORM SUBMISSION (Transactional Logic) (NO CHANGES HERE)
// =========================================================================
$insert_error = "";

// Start a transaction to ensure atomicity
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $conn->begin_transaction(); 

    try {
        $treatmentID = $_POST['treatmentID'] ?? $nextTreatmentID;
        $vetID = $_POST['vetID'] ?? $currentVetID;
        $appointmentID = $_POST['appointmentID'] ?? $currentApptID;
        $treatmentDate = $_POST['treatmentDate'] ?? '';
        $treatmentDescription = $_POST['treatmentDescription'] ?? '';
        $treatmentStatus = $_POST['treatmentStatus'] ?? '';
        $diagnosis = $_POST['diagnosis'] ?? '';
        $treatmentFee = (float)($_POST['treatmentFee'] ?? 0.00); 
        $finalTreatmentFee = $treatmentFee; 

        // --- STEP 1: Insert into TREATMENT table ---
        $sql_insert_treatment = "INSERT INTO TREATMENT (treatmentID, treatmentDate, treatmentDescription, treatmentStatus, diagnosis, treatmentFee, vetID, appointmentID) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";

        if ($stmt_treatment = $conn->prepare($sql_insert_treatment)) {
            $stmt_treatment->bind_param("sssssdss", $treatmentID, $treatmentDate, $treatmentDescription, $treatmentStatus, $diagnosis, $treatmentFee, $vetID, $appointmentID);
            if (!$stmt_treatment->execute()) {
                throw new Exception("Treatment Insertion Failed: " . $stmt_treatment->error);
            }
            $stmt_treatment->close();
        } else {
            throw new Exception("Treatment Prepare Failed: " . $conn->error);
        }
        
        // --- STEP 2: Process Medicine Details ---
        $total_medicine_cost = 0.00;
        $medicine_ids = $_POST['medicineID'] ?? [];
        $quantities = $_POST['quantityUsed'] ?? [];
        $dosages = $_POST['dosage'] ?? [];
        $instructions = $_POST['instruction'] ?? [];

        if (!empty($medicine_ids) && !empty($medicine_ids[0])) { 
            // medicationID is omitted here, relying on the database AUTO_INCREMENT
            $sql_insert_med_details = "INSERT INTO MEDICINE_DETAILS (quantityUsed, dosage, instruction, medicineCost, treatmentID, medicineID) VALUES (?, ?, ?, ?, ?, ?)";
            $sql_update_med_stock = "UPDATE MEDICINE SET stockQuantity = stockQuantity - ? WHERE medicineID = ?";
            $sql_get_price = "SELECT unitPrice, stockQuantity FROM MEDICINE WHERE medicineID = ?";

            // Check if preparations are successful
            if (!$stmt_med_details = $conn->prepare($sql_insert_med_details)) {
                 throw new Exception("Medicine Details Prepare Failed: " . $conn->error);
            }
            if (!$stmt_update_stock = $conn->prepare($sql_update_med_stock)) {
                 throw new Exception("Stock Update Prepare Failed: " . $conn->error);
            }
            if (!$stmt_get_price = $conn->prepare($sql_get_price)) {
                 throw new Exception("Price Fetch Prepare Failed: " . $conn->error);
            }
            
            foreach ($medicine_ids as $key => $medID) {
                $qty = (int)$quantities[$key];
                
                // Get Unit Price and Stock Quantity
                $stmt_get_price->bind_param("s", $medID);
                $stmt_get_price->execute();
                $result_price = $stmt_get_price->get_result();
                $price_row = $result_price->fetch_assoc();
                
                if (!$price_row) {
                     throw new Exception("Medicine ID {$medID} not found in stock.");
                }
                
                $unit_price = (float)$price_row['unitPrice'];
                $available_stock = (int)$price_row['stockQuantity'];
                
                if ($qty <= 0) {
                     throw new Exception("Quantity used for {$medID} must be positive.");
                }
                if ($qty > $available_stock) {
                    throw new Exception("Insufficient stock for {$medID}. Available: {$available_stock}, Requested: {$qty}.");
                }
                
                $medicine_cost = $unit_price * $qty;
                $total_medicine_cost += $medicine_cost;
                
                // Insert into MEDICINE_DETAILS
                $stmt_med_details->bind_param("isdsss", $qty, $dosages[$key], $instructions[$key], $medicine_cost, $treatmentID, $medID);
                if (!$stmt_med_details->execute()) {
                     throw new Exception("Medicine Details Insertion Failed: " . $stmt_med_details->error);
                }
                
                // Update MEDICINE stockQuantity (Decrease stock)
                $stmt_update_stock->bind_param("is", $qty, $medID);
                if (!$stmt_update_stock->execute()) {
                    throw new Exception("Stock Update Failed: " . $stmt_update_stock->error);
                }
            }
            
            $stmt_med_details->close();
            $stmt_update_stock->close();
            $stmt_get_price->close();
        }

        // --- STEP 3: Final Update TREATMENT FEE (Base Fee + Medicine Cost) ---
        $finalTreatmentFee = $treatmentFee + $total_medicine_cost;
        
        $sql_update_fee = "UPDATE TREATMENT SET treatmentFee = ? WHERE treatmentID = ?";
        if ($stmt_update_fee = $conn->prepare($sql_update_fee)) {
            $stmt_update_fee->bind_param("ds", $finalTreatmentFee, $treatmentID);
             if (!$stmt_update_fee->execute()) {
                 throw new Exception("Fee Update Failed: " . $stmt_update_fee->error);
            }
            $stmt_update_fee->close();
        } else {
             throw new Exception("Fee Update Prepare Failed: " . $conn->error);
        }
        
        // --- COMMIT TRANSACTION & REDIRECT ---
        $conn->commit();

        // FIX: Calculate the next ID and store it in the session before redirecting
        $number = intval(substr($treatmentID, 1));
        $number++;
        $next_id_for_ui = "T" . str_pad($number, 3, "0", STR_PAD_LEFT);
        $_SESSION['nextTreatmentID'] = $next_id_for_ui; 
        
        // Build the redirect URL
        $redirect_url = $_SERVER['PHP_SELF'] . "?success=true";
        if (isset($_GET['appt_id'])) {
            $redirect_url .= "&appt_id=" . urlencode($currentApptID);
        }
        if (isset($_GET['sort'])) {
            $redirect_url .= "&sort=" . urlencode($sort_by);
        }

        header("Location: " . $redirect_url);
        exit();


    } catch (Exception $e) {
        // --- ROLLBACK TRANSACTION on error ---
        $conn->rollback();
        $insert_error = "Transaction Failed: " . $e->getMessage();
    }
}
?>

<?php include 'frontend/header.php'; ?>

<script src="https://cdn.tailwindcss.com"></script>
<script>
    tailwind.config = {
      corePlugins: {
        preflight: false, // CRITICAL: This prevents Tailwind from breaking the Bootstrap header
      }
    }
</script>

<style>
    @import url('https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700&display=swap');
    
    /* Wrapper to push content down because header.php uses .fixed-top */
    .main-content-wrapper {
        margin-top: 80px; /* Adjust based on your header height */
        font-family: 'Poppins', sans-serif;
        background-color: #f4f6f8; /* Kept light background */
        min-height: 80vh;
    }

    /* 🎨 THEME CHANGE: Light & Teal Aesthetic */
    :root { 
        --primary-color: #00798C; /* Dark Teal - for buttons, headers, accents */
        --secondary-color: #D1EAEF; /* Very Light Cyan - for light backgrounds/highlights */
    }
    
    /* Scoped styles to ensure they apply even with preflight disabled */
    .custom-header-bg { 
        background-color: white; /* Changed to White */
        color: var(--primary-color); /* Changed text to Primary Color */
        padding: 2.5rem 0; 
        margin-bottom: 2rem; 
        box-shadow: 0 4px 10px rgba(0, 0, 0, 0.05); /* Lighter shadow */
        border-bottom: 3px solid var(--primary-color); /* Added subtle bottom border */
    }

    .custom-card { 
        box-shadow: 0 0 20px rgba(0, 0, 0, 0.05); 
        border: 1px solid #e5e7eb; 
        background: white; 
    }

    /* 🎨 THEME CHANGE: Success/Error Messages */
    .success-message { 
        background-color: var(--secondary-color); 
        color: #055a64; /* Darker text for readability */
        border-left: 5px solid var(--primary-color); 
        padding: 1rem; 
        margin-bottom: 1.5rem; 
    }
    .error-message { 
        background-color: #f8d7da; /* Retained light red background */
        color: #721c24; 
        border-left: 5px solid #dc3545; 
        padding: 1rem; 
        margin-bottom: 1.5rem; 
    }
    
    /* Ensure inputs look good without preflight */
    input[type="text"], input[type="date"], input[type="number"], select, textarea {
        display: block;
        width: 100%;
        padding: 0.75rem;
        border: 1px solid #d1d5db;
        border-radius: 0.375rem;
        transition: border-color 0.15s ease-in-out, box-shadow 0.15s ease-in-out;
    }
    input:focus, select:focus, textarea:focus {
        border-color: var(--primary-color);
        box-shadow: 0 0 0 0.1rem rgba(0, 121, 140, 0.25); /* Teal focus glow */
        outline: none;
    }
    input:read-only { background-color: #f3f4f6; color: #6b7280; cursor: not-allowed; }

    /* 🎨 THEME CHANGE: Table Header */
    .table thead tr th {
        background-color: var(--secondary-color) !important; /* Light Teal header */
        color: var(--primary-color) !important;
        font-weight: 700;
    }

</style>

<main class="main-content-wrapper pb-10">

    <div class="custom-header-bg">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
            <h1 class="text-3xl md:text-4xl font-bold" style="color: var(--primary-color);">Vet Clinic Treatment Portal</h1>
            <p class="mt-1 text-lg" style="color: #6b7280;">Logged in as Vet: <strong><?php echo htmlspecialchars($currentVetID); ?></strong></p>
        </div>
    </div>

    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
        
        <?php 
        if ($insert_success) echo '<div class="success-message rounded-md font-semibold">Treatment record added successfully! Total fee includes medicine cost.</div>';
        if ($insert_error) echo '<div class="error-message rounded-md font-semibold">Insertion Failed: ' . htmlspecialchars($insert_error) . '</div>';
        ?>

        <div class="custom-card p-6 md:p-8 rounded-lg mb-10">
            <h2 class="text-xl md:text-2xl font-bold text-gray-800 mb-6 border-b-2 pb-3" style="color: var(--primary-color); border-color: var(--secondary-color);">Add New Treatment</h2>
            
            <form action="" method="POST" id="treatmentForm">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 md:gap-6">
                    
                    <div class="lg:col-span-1">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Treatment ID </label>
                        <input type="text" name="treatmentID" value="<?php echo $nextTreatmentID; ?>" readonly>
                    </div>

                    <div class="lg:col-span-1">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Appointment ID</label>
                        <input type="text" name="appointmentID" value="<?php echo $currentApptID; ?>" readonly>
                    </div>

                    <div class="lg:col-span-1">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Vet ID</label>
                        <input type="text" name="vetID" value="<?php echo $currentVetID; ?>" readonly>
                    </div>
                    
                    <div class="lg:col-span-1">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Status</label>
                        <select name="treatmentStatus" required>
                            <option value="Pending">Pending</option>
                            <option value="In Progress">In Progress</option>
                            <option value="Completed">Completed</option>
                        </select>
                    </div>

                    <div class="lg:col-span-1">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Date</label>
                        <input type="date" name="treatmentDate" required>
                    </div>

                    <div class="lg:col-span-1">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Base Fee (RM)</label>
                        <input type="number" name="treatmentFee" id="baseFee" step="0.01" placeholder="50.00" value="0.00" required>
                    </div>

                    <div class="lg:col-span-2">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Diagnosis</label>
                        <input type="text" name="diagnosis" placeholder="Fever, broken leg, etc.">
                    </div>

                    <div class="lg:col-span-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Description / Procedure</label>
                        <textarea name="treatmentDescription" rows="3" required placeholder="Detailed notes..."></textarea>
                    </div>
                    
                </div>
                
                <div class="mt-8 border-t pt-6" style="border-color: var(--secondary-color);">
                    <h3 class="text-lg font-bold text-gray-800 mb-4" style="color: var(--primary-color);">Medicine Dispensed</h3>
                    <div id="medicine-details-container" class="space-y-4">
                        </div>
                    <button type="button" id="addMedicineBtn" style="background-color: var(--primary-color);" class="mt-4 flex items-center justify-center space-x-2 text-white font-semibold py-2 px-4 rounded-lg shadow-md hover:opacity-90 transition duration-300">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="w-5 h-5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        <span>Add Medicine</span>
                    </button>
                    
                    <div class="mt-6 p-4 rounded-md lg:col-span-4" style="background-color: var(--secondary-color); border: 1px solid var(--primary-color);">
                        <p class="font-bold" style="color: var(--primary-color);">Total Fee (Base + Medicine): RM <span id="total-fee-display">0.00</span></p>
                    </div>
                </div>


                <div class="lg:col-span-4 mt-6">
                    <button type="submit" style="background-color: var(--primary-color);" class="w-full flex justify-center py-3 px-4 border border-transparent rounded-lg shadow-lg text-lg font-semibold text-white hover:opacity-90 transition duration-300">
                        Add Treatment Record
                    </button>
                </div>
            </form>
        </div>
        <?php
        // Re-connect for the SELECT query since the previous connection was closed in the transaction scope
        $conn_select = new mysqli(DB_SERVER, DB_USERNAME, DB_PASSWORD, DB_NAME);
        
        // --- 4. PAGINATION LOGIC ---
        $limit = 5; // Number of records per page
        $page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
        $offset = ($page - 1) * $limit;
        
        // First, get the total number of records
        $sql_count = "SELECT COUNT(*) AS total FROM TREATMENT";
        $result_count = $conn_select->query($sql_count);
        $total_rows = $result_count ? $result_count->fetch_assoc()['total'] : 0;
        $total_pages = ceil($total_rows / $limit);
        
        // SQL uses the dynamic $order_clause and adds LIMIT/OFFSET
        $sql_select = "SELECT treatmentID, treatmentDate, treatmentDescription, treatmentStatus, diagnosis, treatmentFee, vetID 
                       FROM TREATMENT 
                       ORDER BY " . $order_clause . " 
                       LIMIT " . $limit . " OFFSET " . $offset;
        $result = $conn_select->query($sql_select);
        
        // --- End PAGINATION LOGIC ---
        
        $has_records = $result && $result->num_rows > 0;
        ?>

        <div class="custom-card p-6 md:p-8 rounded-lg mb-8">
            <h2 class="text-xl md:text-2xl font-bold text-gray-800 mb-6 border-b-2 pb-3 flex justify-between items-center" style="color: var(--primary-color); border-color: var(--secondary-color);">
                <span>Existing Treatments (<?php echo $total_rows; ?> Records)</span>
                <button type="button" id="toggleTreatmentsBtn" class="text-white font-semibold py-1 px-3 rounded-lg shadow-md hover:opacity-90 transition duration-300 text-sm" style="background-color: var(--primary-color);">
                    <span id="toggleText">Minimize</span>
                    <svg id="toggleIcon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-4 h-4 inline-block ml-1 transition-transform transform rotate-180">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 15.75 7.5-7.5 7.5 7.5" />
                    </svg>
                </button>
            </h2>
            
            <div id="treatmentListContent" class="space-y-4">
                <div class="flex justify-end mb-4">
                    <form method="GET" action="" class="flex items-center space-x-3">
                        <?php if (isset($_GET['appt_id'])): ?>
                            <input type="hidden" name="appt_id" value="<?php echo htmlspecialchars($currentApptID); ?>">
                        <?php endif; ?>
                        
                        <?php if ($page > 1): ?>
                            <input type="hidden" name="page" value="<?php echo htmlspecialchars($page); ?>">
                        <?php endif; ?>
                        
                        <label for="sort" class="text-sm font-medium text-gray-700">Sort By:</label>
                        <select name="sort" id="sort" class="p-2 border border-gray-300 rounded-lg text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 transition duration-150">
                            <option value="date_desc" <?php echo $sort_by == 'date_desc' ? 'selected' : ''; ?>>Latest Date</option>
                            <option value="date_asc" <?php echo $sort_by == 'date_asc' ? 'selected' : ''; ?>>Oldest Date</option>
                            <option value="id_desc" <?php echo $sort_by == 'id_desc' ? 'selected' : ''; ?>>ID (Highest to Lowest)</option>
                            <option value="id_asc" <?php echo $sort_by == 'id_asc' ? 'selected' : ''; ?>>ID (Lowest to Highest)</option>
                        </select>
                        <button type="submit" style="background-color: var(--primary-color);" class="text-white font-semibold py-2 px-4 rounded-lg shadow-md hover:opacity-90 transition duration-300 text-sm">
                            Apply Sort
                        </button>
                    </form>
                </div>
                
                <?php
                if ($has_records) {
                    echo '<div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200 border table">';
                    echo '<thead class="bg-blue-50"><tr>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-600 uppercase">ID</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Date</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Status</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Diagnosis / Description</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Total Fee</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Vet</th>
                          </tr></thead>';
                    echo '<tbody class="bg-white divide-y divide-gray-100">';
    
                    while($row = $result->fetch_assoc()) {
                        // 🎨 THEME CHANGE: Status pill colors adjusted for better contrast with the new theme
                        $status_class = match ($row['treatmentStatus']) {
                            'Completed' => 'bg-green-100 text-green-700 ring-1 ring-green-600/20',
                            'In Progress' => 'bg-blue-100 text-blue-700 ring-1 ring-blue-600/20',
                            'Pending' => 'bg-yellow-100 text-yellow-700 ring-1 ring-yellow-600/20',
                            default => 'bg-gray-100 text-gray-700 ring-1 ring-gray-600/20',
                        };
                        echo '<tr>';
                        echo '<td class="px-6 py-4 text-sm font-medium text-gray-900">' . htmlspecialchars($row['treatmentID']) . '</td>';
                        echo '<td class="px-6 py-4 text-sm text-gray-600">' . htmlspecialchars($row['treatmentDate']) . '</td>';
                        echo '<td class="px-6 py-4"><span class="px-3 py-1 inline-flex text-xs font-semibold rounded-full ' . $status_class . '">' . htmlspecialchars($row['treatmentStatus']) . '</span></td>';
                        $diag = !empty($row['diagnosis']) ? $row['diagnosis'] : $row['treatmentDescription'];
                        echo '<td class="px-6 py-4 text-sm text-gray-600 truncate max-w-xs">' . htmlspecialchars($diag) . '</td>';
                        echo '<td class="px-6 py-4 text-sm font-bold text-gray-900">RM ' . number_format($row['treatmentFee'], 2) . '</td>';
                        echo '<td class="px-6 py-4 text-sm text-gray-600">' . htmlspecialchars($row['vetID']) . '</td>';
                        echo '</tr>';
                    }
                    echo '</tbody></table></div>';
                    
                    // --- 5. PAGINATION CONTROLS ---
                    if ($total_pages > 1) {
                        echo '<div class="mt-4 flex items-center justify-between">';
                        
                        // Previous Button
                        $prev_disabled = $page <= 1 ? 'opacity-50 cursor-not-allowed' : '';
                        $prev_page = $page - 1;
                        // Preserve existing appt_id parameter in URL
                        $prev_url = "?page={$prev_page}&sort={$sort_by}" . (isset($_GET['appt_id']) ? "&appt_id={$currentApptID}" : "");
                        echo '<a href="' . ($page <= 1 ? '#' : $prev_url) . '" class="inline-flex items-center px-4 py-2 text-sm font-medium rounded-lg border border-gray-300 bg-white hover:bg-gray-50 ' . $prev_disabled . '" style="color: var(--primary-color);">';
                        echo '<svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path></svg>Previous';
                        echo '</a>';
                        
                        // Page Status
                        echo '<span class="text-sm font-medium text-gray-700">Page <span class="font-bold">' . $page . '</span> of <span class="font-bold">' . $total_pages . '</span></span>';
    
                        // Next Button
                        $next_disabled = $page >= $total_pages ? 'opacity-50 cursor-not-allowed' : '';
                        $next_page = $page + 1;
                        $next_url = "?page={$next_page}&sort={$sort_by}" . (isset($_GET['appt_id']) ? "&appt_id={$currentApptID}" : "");
                        echo '<a href="' . ($page >= $total_pages ? '#' : $next_url) . '" class="inline-flex items-center px-4 py-2 text-sm font-medium rounded-lg border border-gray-300 bg-white hover:bg-gray-50 ' . $next_disabled . '" style="color: var(--primary-color);">';
                        echo 'Next<svg class="w-4 h-4 ml-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>';
                        echo '</a>';
                        
                        echo '</div>';
                    }
                    // --- End PAGINATION CONTROLS ---
                } else {
                    echo '<p class="text-gray-500 py-4">No treatments found.</p>';
                }
                $conn_select->close();
                // Important: The connection used for form submission ($conn) is closed at the end of the script execution/transaction handling.
                ?>
            </div>
            
        </div>
    </div>
</main>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const medicineContainer = document.getElementById('medicine-details-container');
        const addMedicineBtn = document.getElementById('addMedicineBtn');
        const baseFeeInput = document.getElementById('baseFee');
        const totalFeeDisplay = document.getElementById('total-fee-display');
        let medicineCounter = 0;

        // PHP array of medicines converted to JavaScript
        // This array holds the available medicines fetched from the DB
        const medicines = <?php echo json_encode($medicine_options); ?>;
        
        // ❗ DEBUG CHECK: Check if the medicines array is empty and warn the user
        if (medicines.length === 0) {
            console.warn("Medicine list is empty. Ensure your MEDICINE table has records and the stock filter is configured correctly.");
        }


        // Function to create the HTML for a new medicine row
        function createMedicineRow() {
            const rowId = `med-row-${medicineCounter++}`;
            
            let optionsHtml = '<option value="" data-price="0.00">Select Medicine</option>';
            // FIX: This loop now correctly iterates over the 'medicines' array to populate options.
            medicines.forEach(med => {
                optionsHtml += `<option value="${med.medicineID}" data-price="${parseFloat(med.unitPrice).toFixed(2)}">${med.medicineName} (RM ${parseFloat(med.unitPrice).toFixed(2)} / unit)</option>`;
            });

            const row = document.createElement('div');
            row.id = rowId;
            // 🎨 THEME CHANGE: Background color of medicine row is white for a clean look
            row.className = 'grid grid-cols-1 sm:grid-cols-12 gap-2 p-4 border border-gray-200 rounded-md bg-white shadow-sm';
            row.innerHTML = `
                <div class="col-span-12 sm:col-span-4">
                    <label class="block text-xs font-medium text-gray-700 mb-1">Medicine Name</label>
                    <select class="medicine-select" name="medicineID[]" required>
                        ${optionsHtml}
                    </select>
                </div>
                
                <div class="col-span-6 sm:col-span-2">
                    <label class="block text-xs font-medium text-gray-700 mb-1">Qty Used</label>
                    <input type="number" name="quantityUsed[]" class="quantity-input" min="1" value="1" required>
                </div>

                <div class="col-span-6 sm:col-span-3">
                    <label class="block text-xs font-medium text-gray-700 mb-1">Dosage</label>
                    <input type="text" name="dosage[]" placeholder="e.g. 5ml or 2 tablets" required>
                </div>

                <div class="col-span-10 sm:col-span-2 flex items-center pt-2 sm:pt-0">
                    <p class="text-sm font-semibold text-gray-800">Cost: RM <span class="subtotal-display">0.00</span></p>
                </div>

                <div class="col-span-2 sm:col-span-1 flex justify-end items-end">
                    <button type="button" class="remove-medicine-btn text-red-600 hover:text-red-800 font-bold py-1 px-2 rounded">
                        &times;
                    </button>
                </div>
                
                <div class="col-span-12">
                    <label class="block text-xs font-medium text-gray-700 mb-1">Instruction</label>
                    <input type="text" name="instruction[]" placeholder="Instruction to the owner" required>
                </div>
            `;
            
            // Attach event listeners for calculation
            const selectElement = row.querySelector('.medicine-select');
            const quantityInput = row.querySelector('.quantity-input');
            const removeButton = row.querySelector('.remove-medicine-btn');

            selectElement.addEventListener('change', updateRowCalculation);
            quantityInput.addEventListener('input', updateRowCalculation);
            removeButton.addEventListener('click', () => {
                row.remove();
                calculateTotalFee();
            });

            // Initial calculation
            updateRowCalculation.call(selectElement);
            
            medicineContainer.appendChild(row);
        }

        // Function to calculate the cost for a single row and update the total
        function updateRowCalculation() {
            const row = this.closest('.grid');
            const select = row.querySelector('.medicine-select');
            const quantity = row.querySelector('.quantity-input').value;
            const subtotalDisplay = row.querySelector('.subtotal-display');
            
            const selectedOption = select.options[select.selectedIndex];
            // Use parseFloat() to ensure the price is treated as a number
            const unitPrice = parseFloat(selectedOption.getAttribute('data-price')) || 0.00; 
            
            const subtotal = unitPrice * parseInt(quantity || 0);
            
            subtotalDisplay.textContent = subtotal.toFixed(2);
            calculateTotalFee();
        }

        // Function to calculate the total treatment fee
        function calculateTotalFee() {
            let totalMedicineCost = 0.00;
            
            document.querySelectorAll('.subtotal-display').forEach(span => {
                totalMedicineCost += parseFloat(span.textContent);
            });
            
            // Recalculate base fee from the input to catch manual changes
            const baseFee = parseFloat(baseFeeInput.value) || 0.00; 
            const finalTotal = baseFee + totalMedicineCost;
            
            totalFeeDisplay.textContent = finalTotal.toFixed(2);
        }
        
        // Event listeners for the page
        addMedicineBtn.addEventListener('click', createMedicineRow);
        baseFeeInput.addEventListener('input', calculateTotalFee);
        
        // Initial setup
        calculateTotalFee();
        
        // --- NEW: Collapse/Expand Feature ---
        const toggleButton = document.getElementById('toggleTreatmentsBtn');
        const treatmentContent = document.getElementById('treatmentListContent');
        const toggleText = document.getElementById('toggleText');
        const toggleIcon = document.getElementById('toggleIcon');
        
        // Set initial state (default is open/minimized is to close)
        let isExpanded = true; 
        
        toggleButton.addEventListener('click', () => {
            isExpanded = !isExpanded;
            
            if (isExpanded) {
                // Show content
                treatmentContent.style.display = 'block';
                toggleText.textContent = 'Minimize';
                // Rotate icon up
                toggleIcon.classList.remove('rotate-0'); 
                toggleIcon.classList.add('rotate-180');
            } else {
                // Hide content
                treatmentContent.style.display = 'none';
                toggleText.textContent = 'Expand';
                // Rotate icon down
                toggleIcon.classList.remove('rotate-180');
                toggleIcon.classList.add('rotate-0'); 
            }
        });
        
        // --- End Collapse/Expand Feature ---
    });
</script>

<?php include 'frontend/footer.php'; ?>