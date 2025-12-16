<?php
// Include the database connection (Ensure 'connection.php' defines $conn and handles errors)
include 'connection.php';

// Check if the connection is valid, otherwise stop.
if (!isset($conn) || $conn->connect_error) {
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Database connection failed: ' . ($conn->connect_error ?? 'Check connection.php')]);
        exit;
    } else {
        die("<h1>Database Connection Error</h1><p>Please check your <code>connection.php</code> file.</p>");
    }
}

// =========================================================================
// PHP BACKEND: Handle AJAX Requests (CRUD Logic for MEDICINE TABLE)
// =========================================================================

// This block executes if a specific CRUD action is requested via AJAX.
if ($_SERVER['REQUEST_METHOD'] === 'POST' || $_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action'])) {
    
    header('Content-Type: application/json');

    $action = $_REQUEST['action'] ?? null;
    $data = [];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $json_input = file_get_contents('php://input');
        $data = json_decode($json_input, true);
        $action = $data['action'] ?? $action;
    }

    $response = ['status' => 'error', 'message' => 'Invalid action or request.'];

    try {
        switch ($action) {
            case 'read':
                // READ: Fetch all medicine data
                $sql = "SELECT medicineID, medicineName, stockQuantity, expiryDate, dosageInstructions, unitPrice FROM MEDICINE ORDER BY medicineName ASC";
                $result = $conn->query($sql);
                $inventory = [];
                
                if ($result) {
                    while($row = $result->fetch_assoc()) {
                        $inventory[] = [
                            // ID is kept as string (e.g., 'M001')
                            'id' => $row['medicineID'], 
                            'name' => $row['medicineName'],
                            'stock' => (int)$row['stockQuantity'],
                            'expiryDate' => $row['expiryDate'],
                            'dosage' => $row['dosageInstructions'],
                            'unitPrice' => (float)$row['unitPrice']
                        ];
                    }
                    $response = ['status' => 'success', 'data' => $inventory];
                } else {
                    throw new Exception("SQL Error during READ: " . $conn->error);
                }
                break;

            case 'create':
                // --- FIX: Logic to generate the next sequential alphanumeric medicineID ---
                $sql_get_last = "SELECT medicineID FROM MEDICINE ORDER BY CAST(SUBSTRING(medicineID, 2) AS UNSIGNED) DESC LIMIT 1";
                $result_last = $conn->query($sql_get_last);
                $lastID = 'M000'; // Default starting point if table is empty
                
                if ($result_last && $result_last->num_rows > 0) {
                    $row = $result_last->fetch_assoc();
                    $lastID = $row['medicineID'];
                }

                $nextMedicineID = 'M001';
                if (preg_match('/(\d+)$/', $lastID, $matches)) {
                    $number = intval($matches[0]);
                    $number++;
                    // Preserve leading zeros
                    $nextMedicineID = "M" . str_pad($number, strlen($matches[0]), "0", STR_PAD_LEFT);
                }
                // -------------------------------------------------------------------------
                
                // CREATE: Insert new medicine
                $sql = "INSERT INTO MEDICINE (medicineID, medicineName, stockQuantity, expiryDate, dosageInstructions, unitPrice) VALUES (?, ?, ?, ?, ?, ?)";
                if ($stmt = $conn->prepare($sql)) {
                    $stock = (int)$data['stock'];
                    $unitPrice = (string)$data['unitPrice']; 
                    
                    // Binding parameters: s s i s s s (ID, Name, Stock, Expiry, Dosage, Price)
                    $stmt->bind_param("ssisss", $nextMedicineID, $data['name'], $stock, $data['expiryDate'], $data['dosage'], $unitPrice);

                    if (!$stmt->execute()) {
                        throw new Exception("Insert failed: " . $stmt->error);
                    }
                    // Note: insert_id is often 0 for non-auto-increment fields, but the record is created.
                    $response = ['status' => 'success', 'message' => 'Medicine added successfully.', 'new_id' => $nextMedicineID];
                    $stmt->close();
                } else {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                break;

            case 'update':
                // UPDATE: Modify existing medicine
                if (!isset($data['id'])) {
                    throw new Exception("Medicine ID required for update.");
                }
                
                $sql = "UPDATE MEDICINE SET medicineName=?, stockQuantity=?, expiryDate=?, dosageInstructions=?, unitPrice=? WHERE medicineID=?";
                if ($stmt = $conn->prepare($sql)) {
                    
                    // CRITICAL FIX: Ensure Data Types are Correctly Cast for Binding
                    $stock = (int)$data['stock'];
                    $unitPrice = (string)$data['unitPrice']; 
                    $id = $data['id']; 
                    
                    // Binding parameters: s i s s s s 
                    $stmt->bind_param("sissss", $data['name'], $stock, $data['expiryDate'], $data['dosage'], $unitPrice, $id);
                    
                    if (!$stmt->execute()) {
                        throw new Exception("Update failed: " . $stmt->error);
                    }
                    
                    if ($stmt->affected_rows >= 0) { // >= 0 ensures success even if no changes were made
                        $response = ['status' => 'success', 'message' => 'Medicine updated successfully.'];
                    } else {
                        $response = ['status' => 'success', 'message' => 'Medicine details saved (or no changes detected).'];
                    }
                    $stmt->close();
                } else {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                break;

            case 'delete':
                // DELETE: Remove a medicine
                $id = $data['id'] ?? null;
                if (!$id) {
                    throw new Exception("Medicine ID required for deletion.");
                }
                $sql = "DELETE FROM MEDICINE WHERE medicineID=?";
                if ($stmt = $conn->prepare($sql)) {
                    // FIX: Binding type for ID is definitely 's' (string)
                    $stmt->bind_param("s", $id); 
                    if (!$stmt->execute()) {
                        throw new Exception("Delete failed: " . $stmt->error);
                    }
                    $response = ['status' => 'success', 'message' => 'Medicine deleted successfully.'];
                    $stmt->close();
                } else {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                break;
            
            default:
                $response = ['status' => 'error', 'message' => 'Unknown action requested.'];
                break;
        }

    } catch (Exception $e) {
        $response = ['status' => 'error', 'message' => $e->getMessage()];
    }
    
    $conn->close();
    echo json_encode($response);
    exit;
}

// Close the connection if the script is proceeding to render HTML
if ($conn instanceof mysqli) {
    $conn->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Medicine Inventory Management</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700&display=swap');
        
        /* 🎨 THEME CHANGE: Light & Teal Aesthetic */
        :root { 
            --primary-color: #00798C; /* Dark Teal - for accents */
            --secondary-color: #D1EAEF; /* Very Light Cyan - for light backgrounds/highlights */
        }
        
        body { 
            font-family: 'Poppins', sans-serif; 
            background-color: #f4f6f8; 
        }

        /* 🎨 THEME CHANGE: Header Styling */
        .header-bg { 
            background-color: white; 
            color: var(--primary-color); 
            padding: 2.5rem 0; 
            margin-bottom: 2rem; 
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.05); /* Lighter shadow */
            border-bottom: 3px solid var(--primary-color); /* Added subtle bottom border */
        }

        .card { 
            box-shadow: 0 0 20px rgba(0, 0, 0, 0.05); 
            border: 1px solid #e5e7eb; 
        }

        /* 🎨 THEME CHANGE: Input Focus */
        input[type="text"], input[type="date"], input[type="number"], select {
            display: block;
            width: 100%;
            padding: 0.75rem;
            border: 1px solid #d1d5db;
            border-radius: 0.375rem;
            transition: border-color 0.15s ease-in-out, box-shadow 0.15s ease-in-out;
        }
        input:focus, select:focus {
            border-color: var(--primary-color) !important;
            box-shadow: 0 0 0 0.1rem rgba(0, 121, 140, 0.25) !important; /* Teal focus glow */
            outline: none;
        }
        
        /* 🎨 THEME CHANGE: Table Header */
        .min-w-full thead tr th {
            background-color: var(--secondary-color) !important; /* Light Teal header */
            color: var(--primary-color) !important;
            font-weight: 700;
        }
    </style>
</head>
<body>
    
    <div class="header-bg">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
            <h1 class="text-3xl md:text-4xl font-bold" style="color: var(--primary-color);">Medicine Inventory Management</h1>
            <p class="mt-1 text-lg" style="color: #6b7280;">Manage Stock, Pricing & Details</p>
        </div>
    </div>

    <main class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pb-10">

        <div id="notification" class="hidden p-4 mb-6 text-center rounded-lg font-semibold" role="alert"></div>
        <script>
            // Custom notification function to use the new theme colors
            function showNotification(message, type = 'success') {
                const notification = document.getElementById('notification');
                notification.textContent = message;
                
                notification.className = 'p-4 mb-6 text-center rounded-lg font-semibold';
                
                if (type === 'success') {
                    // Teal-based success
                    notification.classList.add('bg-green-100', 'text-green-800');
                } else if (type === 'error') {
                    // Retain red for clear error warning
                    notification.classList.add('bg-red-100', 'text-red-800');
                }

                notification.classList.remove('hidden');
                setTimeout(() => {
                    notification.classList.add('hidden');
                }, 5000); 
            }
        </script>
        <div class="card bg-white p-6 md:p-8 rounded-lg mb-10" id="formCard">
            <div class="flex justify-between items-center border-b-2 pb-3 mb-6" style="border-color: var(--secondary-color);">
                <h2 class="text-xl md:text-2xl font-bold text-gray-800" style="color: var(--primary-color);" id="formTitle">Add New Medicine</h2>
                <button type="button" onclick="resetForm()" class="text-sm text-gray-500 hover:text-red-600 underline transition duration-150">Reset Form</button>
            </div>
            
            <form id="medicineForm" class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <input type="hidden" id="medicineId" name="medicineId"> 

                <div class="col-span-1">
                    <label for="name" class="block text-sm font-medium text-gray-700">Medicine Name</label>
                    <input type="text" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-3 border" id="name" name="name" required placeholder="e.g. Paracetamol">
                </div>
                
                <div class="col-span-1">
                    <label for="stock" class="block text-sm font-medium text-gray-700">Stock Quantity</label>
                    <input type="number" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-3 border" id="stock" name="stock" required min="0">
                </div>

                <div class="col-span-1">
                    <label for="expiryDate" class="block text-sm font-medium text-gray-700">Expiry Date</label>
                    <input type="date" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-3 border" id="expiryDate" name="expiryDate" required>
                </div>

                <div class="col-span-1">
                    <label for="unitPrice" class="block text-sm font-medium text-gray-700">Unit Price (RM)</label>
                    <input type="number" step="0.01" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-3 border" id="unitPrice" name="unitPrice" required min="0.01">
                </div>

                <div class="col-span-1 md:col-span-2">
                    <label for="dosage" class="block text-sm font-medium text-gray-700">Dosage Instruction</label>
                    <input type="text" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm p-3 border" id="dosage" name="dosage" placeholder="e.g., 1 tablet 3 times a day" required>
                </div>

                <div class="col-span-1 md:col-span-2 mt-2">
                    <button type="submit" id="formSubmitButton" style="background-color: var(--primary-color);" class="w-full flex justify-center py-3 px-4 border border-transparent rounded-lg shadow-lg text-lg font-semibold text-white hover:opacity-90 transition duration-300">
                        <i class="fas fa-plus mr-2" id="formIcon"></i> Add Medicine
                    </button>
                </div>
            </form>
        </div>

        <div class="card bg-white p-6 md:p-8 rounded-lg mb-8">
            <div class="flex flex-col md:flex-row justify-between items-center mb-6 border-b-2 pb-3" style="border-color: var(--secondary-color);">
                <h2 class="text-xl md:text-2xl font-bold text-gray-800" style="color: var(--primary-color);">Current Inventory</h2>
                <input type="text" id="searchInput" 
                       class="mt-2 md:mt-0 block w-full md:w-64 rounded-md border-gray-300 shadow-sm p-2 border text-sm" 
                       placeholder="Search..." onkeyup="renderMedicineList()">
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 border">
                    <thead class="bg-blue-50">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Name</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Stock</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Expiry</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Dosage</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Price (RM)</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="medicineTableBody" class="bg-white divide-y divide-gray-100">
                        </tbody>
                </table>
            </div>
        </div>

    </main>

<script>
    // 1. Data Store (Will be populated by PHP via AJAX)
    let medicineInventory = [];

    // --- UTILITY FUNCTIONS ---
    // (showNotification function moved into HTML script tag for theme access)

    // --- BACKEND API CALLS (AJAX) ---
    
    async function fetchInventory() {
        try {
            // Self-referencing the file for AJAX actions
            const response = await fetch(`medicinedetails.php?action=read`);
            const result = await response.json();

            if (result.status === 'success') {
                medicineInventory = result.data;
                renderMedicineList();
            } else {
                showNotification(`Failed to load inventory: ${result.message}`, 'error');
            }
        } catch (e) {
            showNotification(`Network error while fetching inventory.`, 'error');
        }
    }

    async function sendData(action, data) {
        data.action = action; // Add action to the payload
        try {
            // Self-referencing the file for AJAX actions
            const response = await fetch('medicinedetails.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(data)
            });
            const result = await response.json();
            
            if (result.status === 'success') {
                showNotification(result.message, 'success');
                await fetchInventory(); // Re-read data from database to update the list
                return true;
            } else {
                showNotification(`Operation failed: ${result.message}`, 'error');
                return false;
            }
        } catch (e) {
            showNotification(`Network error during ${action} operation.`, 'error');
            return false;
        }
    }

    // --- CRUD FUNCTIONS (FRONT-END) ---

    async function insertMedicine(data) {
        await sendData('create', data);
    }

    async function updateMedicine(id, data) {
        data.id = id;
        await sendData('update', data);
    }
    
    async function deleteMedicine(id) {
        if (confirm('Are you sure you want to delete this medicine? This action cannot be undone.')) {
            await sendData('delete', { id });
        }
    }
    
    // --- UI/RENDERING FUNCTIONS ---

    function renderMedicineList() {
        const tableBody = document.getElementById('medicineTableBody');
        const searchInput = document.getElementById('searchInput').value.toLowerCase();
        let html = '';

        const filteredInventory = medicineInventory.filter(medicine => 
            medicine.name.toLowerCase().includes(searchInput)
        );

        if(filteredInventory.length === 0) {
            tableBody.innerHTML = '<tr><td colspan="6" class="px-6 py-4 text-center text-gray-500">No results found.</td></tr>';
            return;
        }

        filteredInventory.forEach(medicine => {
            // Stock Styles
            let stockBadgeClass = '';
            let stockText = '';

            if (medicine.stock > 50) {
                stockBadgeClass = 'bg-green-100 text-green-800 ring-1 ring-green-600/20';
                stockText = 'High';
            } else if (medicine.stock > 0) {
                stockBadgeClass = 'bg-yellow-100 text-yellow-800 ring-1 ring-yellow-600/20';
                stockText = 'Low';
            } else {
                stockBadgeClass = 'bg-red-100 text-red-800 ring-1 ring-red-600/20';
                stockText = 'Out';
            }
            
            const formattedPrice = parseFloat(medicine.unitPrice).toFixed(2);

            html += `
                <tr class="hover:bg-gray-50 transition-colors">
                    <td class="px-6 py-4 text-sm font-medium text-gray-900">${medicine.name}</td>
                    <td class="px-6 py-4">
                        <span class="px-3 py-1 inline-flex text-xs font-semibold rounded-full ${stockBadgeClass}">
                            ${stockText} (${medicine.stock})
                        </span>
                    </td>
                    <td class="px-6 py-4 text-sm text-gray-600">${medicine.expiryDate}</td>
                    <td class="px-6 py-4 text-sm text-gray-600 truncate max-w-xs">${medicine.dosage}</td>
                    <td class="px-6 py-4 text-sm font-bold text-gray-900">${formattedPrice}</td>
                    <td class="px-6 py-4">
                        <button class="text-teal-600 hover:text-teal-800 mr-3" onclick="loadMedicineForEdit('${medicine.id}')">
                            <i class="fas fa-edit"></i>
                        </button>
                        <button class="text-red-600 hover:text-red-800" onclick="deleteMedicine('${medicine.id}')">
                            <i class="fas fa-trash"></i>
                        </button>
                    </td>
                </tr>
            `;
        });

        tableBody.innerHTML = html;
    }

    // 3. Form Submission Handler
    document.getElementById('medicineForm').addEventListener('submit', async function(e) {
        e.preventDefault();

        const id = document.getElementById('medicineId').value;
        
        // Extract data directly from form fields
        const medicineData = { 
            name: document.getElementById('name').value.trim(),
            stock: parseInt(document.getElementById('stock').value),
            expiryDate: document.getElementById('expiryDate').value,
            dosage: document.getElementById('dosage').value.trim(),
            unitPrice: parseFloat(document.getElementById('unitPrice').value)
        };
        
        if (!medicineData.name || !medicineData.expiryDate || isNaN(medicineData.stock) || isNaN(medicineData.unitPrice)) {
            showNotification('Please fill in all required fields correctly.', 'error');
            return;
        }


        if (id) {
            // Update
            // Pass the ID as a string
            await updateMedicine(id, medicineData);
        } else {
            // Create
            await insertMedicine(medicineData);
        }

        resetForm();
    });

    // 5. Load Data into Form
    function loadMedicineForEdit(id) {
        // FIX: Compare ID as string, which matches the output from the PHP 'read' case.
        const medicine = medicineInventory.find(m => m.id === id); 
        
        if (medicine) {
            // Populate Fields
            document.getElementById('medicineId').value = medicine.id;
            document.getElementById('name').value = medicine.name;
            document.getElementById('stock').value = medicine.stock;
            document.getElementById('expiryDate').value = medicine.expiryDate; 
            document.getElementById('dosage').value = medicine.dosage;
            document.getElementById('unitPrice').value = medicine.unitPrice;

            // Change UI to "Edit Mode"
            document.getElementById('formTitle').textContent = 'Edit Medicine Details (ID: ' + medicine.id + ')';
            const btn = document.getElementById('formSubmitButton');
            btn.innerHTML = '<i class="fas fa-save mr-2"></i> Save Changes';
            btn.style.backgroundColor = '#14b8a6'; // Custom teal color for Edit mode (using tailwind equivalent: teal-500)
            
            // Scroll to form
            document.getElementById('formCard').scrollIntoView({ behavior: 'smooth' });
        } else {
            showNotification('Error: Could not find medicine data for ID ' + id, 'error');
        }
    }

    // 6. Reset Form Helper
    function resetForm() {
        document.getElementById('medicineForm').reset();
        document.getElementById('medicineId').value = '';
        
        document.getElementById('formTitle').textContent = 'Add New Medicine';
        const btn = document.getElementById('formSubmitButton');
        btn.innerHTML = '<i class="fas fa-plus mr-2"></i> Add Medicine';
        btn.style.backgroundColor = 'var(--primary-color)'; // Revert to primary teal color
    }

    // Initial load: Fetch data from the database and render
    document.addEventListener('DOMContentLoaded', fetchInventory);
</script>

</body>
</html>