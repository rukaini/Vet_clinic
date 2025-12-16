<?php
// Include the database connection
// !!! Ensure connection.php uses the correct DB_SERVER, DB_USERNAME, etc. !!!
include 'connection.php';

// Initialize array to hold data
$medicineInventory = [];

// Query matches the table name in your screenshot: MEDICINE
// Note: We leave this PHP logic here as per your original file, 
// though the visual rendering is currently handled by the JS below.
if (isset($conn)) {
    // This query is correct for fetching inventory data
    $sql = "SELECT medicineID, medicineName, stockQuantity, expiryDate, dosageInstructions, unitPrice FROM MEDICINE";
    $result = $conn->query($sql);

    if ($result && $result->num_rows > 0) {
        while($row = $result->fetch_assoc()) {
            $medicineInventory[] = [
                'id' => $row['medicineID'],
                'name' => $row['medicineName'],
                'stock' => (int)$row['stockQuantity'],
                'expiryDate' => $row['expiryDate'],
                'dosage' => $row['dosageInstructions'],
                'unitPrice' => (float)$row['unitPrice']
            ];
        }
    }
    // Check if $conn is valid before trying to close it
    if ($conn instanceof mysqli) {
        $conn->close();
    }
}
?>

<?php //include 'frontend/header.php'; ?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Medicine Inventory List</title>
    <script src="https://cdn.tailwindcss.com"></script>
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
        input[type="text"] {
            transition: border-color 0.15s ease-in-out, box-shadow 0.15s ease-in-out;
            border-color: #d1d5db; /* Default border */
        }
        input[type="text"]:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 0.1rem rgba(0, 121, 140, 0.25); /* Teal focus glow */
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
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <h1 class="text-3xl md:text-4xl font-bold" style="color: var(--primary-color);">Medicine List & Stock View</h1>
            <p class="mt-2 text-lg" style="color: #6b7280;">Current Inventory Status</p>
        </div>
    </div>

    <main class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 pb-10">

        <div class="mb-6">
            <input type="text" id="searchInput" 
                   class="block w-full max-w-md rounded-md border-gray-300 shadow-sm p-3 border" 
                   placeholder="Search medicine by name..." 
                   onkeyup="renderMedicineList()">
        </div>

        <div class="card bg-white p-6 md:p-8 rounded-lg">
            <h2 class="text-xl md:text-2xl font-bold text-gray-800 mb-6 border-b-2 pb-3" style="color: var(--primary-color); border-color: var(--secondary-color);">Inventory List</h2>
            
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 border">
                    <thead class="bg-blue-50">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Name</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Stock Status</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Expiry Date</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Dosage Instruction</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold uppercase">Unit Price (RM)</th>
                        </tr>
                    </thead>
                    <tbody id="medicineTableBody" class="bg-white divide-y divide-gray-100">
                        </tbody>
                </table>
            </div>
        </div>

    </main>

<script>
    // 1. Data Store (Real Database Data Injected Here)
    // *** THIS LINE WAS CHANGED TO USE PHP DATA ***
    let medicineInventory = <?php echo json_encode($medicineInventory); ?>;

    // 2. Read Function
    function renderMedicineList() {
        const tableBody = document.getElementById('medicineTableBody');
        // Retrieve the current data fetched from the database (now in JS variable)
        const searchInput = document.getElementById('searchInput').value.toLowerCase();
        let html = '';

        const filteredInventory = medicineInventory.filter(medicine => 
            medicine.name.toLowerCase().includes(searchInput)
        );

        if (filteredInventory.length === 0) {
            tableBody.innerHTML = '<tr><td colspan="5" class="px-6 py-4 text-center text-gray-500">No medicines found.</td></tr>';
            return;
        }

        filteredInventory.forEach(medicine => {
            // Determine stock styles
            let stockBadgeClass = '';
            let stockText = '';

            // Note: The 'stock' property is the integer value from stockQuantity
            if (medicine.stock > 50) {
                stockBadgeClass = 'bg-green-100 text-green-800 ring-1 ring-green-600/20'; // Cleaned up badge styles
                stockText = 'High Stock';
            } else if (medicine.stock > 0) {
                stockBadgeClass = 'bg-yellow-100 text-yellow-800 ring-1 ring-yellow-600/20'; // Cleaned up badge styles
                stockText = 'Low Stock';
            } else {
                stockBadgeClass = 'bg-red-100 text-red-800 ring-1 ring-red-600/20'; // Cleaned up badge styles
                stockText = 'Out of Stock';
            }
            
            // Ensure price is formatted correctly
            const formattedPrice = parseFloat(medicine.unitPrice).toFixed(2);

            html += `
                <tr class="hover:bg-gray-50 transition-colors">
                    <td class="px-6 py-4 text-sm font-medium text-gray-900">${medicine.name}</td>
                    <td class="px-6 py-4">
                        <span class="px-3 py-1 inline-flex text-xs leading-5 font-semibold rounded-full ${stockBadgeClass}">
                            ${stockText} (${medicine.stock})
                        </span>
                    </td>
                    <td class="px-6 py-4 text-sm text-gray-600">${medicine.expiryDate}</td>
                    <td class="px-6 py-4 text-sm text-gray-600">${medicine.dosage}</td>
                    <td class="px-6 py-4 text-sm font-bold text-gray-900">${formattedPrice}</td>
                </tr>
            `;
        });

        tableBody.innerHTML = html;
    }

    // Initial render
    document.addEventListener('DOMContentLoaded', renderMedicineList);
</script>

</body>
</html>

<?php include 'frontend/footer.php'; ?>