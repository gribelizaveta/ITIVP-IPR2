<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once 'config/database.php';
require_once 'models/Database.php';

class OrderAPI {
    private $db;
    private $requestMethod;
    private $resource;
    private $resourceId;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
        $this->requestMethod = $_SERVER['REQUEST_METHOD'];
        $this->parseRequest();
    }

    private function parseRequest() {
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $segments = explode('/', trim($path, '/'));

        if (count($segments) >= 2 && $segments[0] === 'api') {
            $this->resource = $segments[1];
            $this->resourceId = isset($segments[2]) ? intval($segments[2]) : null;
        } else {
            $this->sendResponse(404, ['error' => 'Endpoint not found']);
        }
    }

    private function authenticate() {
        if (!isset($_SERVER['HTTP_X_API_KEY'])) {
            $this->sendResponse(401, ['error' => 'API key is required']);
        }

        $apiKey = $_SERVER['HTTP_X_API_KEY'];

        try {
            $stmt = $this->db->prepare("SELECT * FROM api_keys WHERE api_key = ? AND is_active = TRUE");
            $stmt->execute([$apiKey]);
            $apiKeyRecord = $stmt->fetch();

            if (!$apiKeyRecord) {
                $this->sendResponse(401, ['error' => 'Invalid API key']);
            }

            return $apiKeyRecord['user_id'];
        } catch (PDOException $e) {
            $this->sendResponse(500, ['error' => 'Authentication failed']);
        }
    }

    public function handleRequest() {
        if ($this->resource !== 'orders') {
            $this->sendResponse(404, ['error' => 'Resource not found']);
        }

        // Аутентификация для всех endpoints кроме OPTIONS
        $userId = $this->authenticate();

        switch ($this->requestMethod) {
            case 'GET':
                $this->handleGet();
                break;
            case 'POST':
                $this->handlePost();
                break;
            case 'PUT':
                $this->handlePut();
                break;
            case 'DELETE':
                $this->handleDelete();
                break;
            default:
                $this->sendResponse(405, ['error' => 'Method not allowed']);
        }
    }

    private function handleGet() {
        if ($this->resourceId) {
            $this->getOrder($this->resourceId);
        } else {
            $this->getAllOrders();
        }
    }

    private function getAllOrders() {
        try {
            $stmt = $this->db->prepare("SELECT * FROM orders ORDER BY created_at DESC");
            $stmt->execute();
            $orders = $stmt->fetchAll();

            $this->sendResponse(200, $orders);
        } catch (PDOException $e) {
            $this->sendResponse(500, ['error' => 'Failed to fetch orders']);
        }
    }

    private function getOrder($id) {
        try {
            $stmt = $this->db->prepare("SELECT * FROM orders WHERE id = ?");
            $stmt->execute([$id]);
            $order = $stmt->fetch();

            if (!$order) {
                $this->sendResponse(404, ['error' => 'Order not found']);
            }

            $this->sendResponse(200, $order);
        } catch (PDOException $e) {
            $this->sendResponse(500, ['error' => 'Failed to fetch order']);
        }
    }

    private function handlePost() {
        $data = $this->getInputData();

        // Валидация
        $errors = $this->validateOrderData($data);
        if (!empty($errors)) {
            $this->sendResponse(400, ['errors' => $errors]);
        }

        try {
            $stmt = $this->db->prepare("
                INSERT INTO orders (user_id, total_amount, status) 
                VALUES (?, ?, ?)
            ");

            $stmt->execute([
                $data['user_id'],
                $data['total_amount'],
                $data['status'] || 'new'
            ]);

            $orderId = $this->db->lastInsertId();

            $this->sendResponse(201, [
                'message' => 'Order created successfully',
                'id' => $orderId
            ]);
        } catch (PDOException $e) {
            $this->sendResponse(500, ['error' => 'Failed to create order: ' . $e->getMessage()]);
        }
    }

    private function handlePut() {
        if (!$this->resourceId) {
            $this->sendResponse(400, ['error' => 'Order ID is required']);
        }

        $data = $this->getInputData();

        // Проверяем существование заказа
        $stmt = $this->db->prepare("SELECT id FROM orders WHERE id = ?");
        $stmt->execute([$this->resourceId]);
        if (!$stmt->fetch()) {
            $this->sendResponse(404, ['error' => 'Order not found']);
        }

        // Валидация
        $errors = $this->validateOrderData($data, false);
        if (!empty($errors)) {
            $this->sendResponse(400, ['errors' => $errors]);
        }

        try {
            $updateFields = [];
            $params = [];

            if (isset($data['user_id'])) {
                $updateFields[] = 'user_id = ?';
                $params[] = $data['user_id'];
            }
            if (isset($data['total_amount'])) {
                $updateFields[] = 'total_amount = ?';
                $params[] = $data['total_amount'];
            }
            if (isset($data['status'])) {
                $updateFields[] = 'status = ?';
                $params[] = $data['status'];
            }

            if (empty($updateFields)) {
                $this->sendResponse(400, ['error' => 'No fields to update']);
            }

            $params[] = $this->resourceId;
            $sql = "UPDATE orders SET " . implode(', ', $updateFields) . " WHERE id = ?";

            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);

            $this->sendResponse(200, ['message' => 'Order updated successfully']);
        } catch (PDOException $e) {
            $this->sendResponse(500, ['error' => 'Failed to update order: ' . $e->getMessage()]);
        }
    }

    private function handleDelete() {
        if (!$this->resourceId) {
            $this->sendResponse(400, ['error' => 'Order ID is required']);
        }

        try {
            // Проверяем существование заказа
            $stmt = $this->db->prepare("SELECT id FROM orders WHERE id = ?");
            $stmt->execute([$this->resourceId]);
            if (!$stmt->fetch()) {
                $this->sendResponse(404, ['error' => 'Order not found']);
            }

            $stmt = $this->db->prepare("DELETE FROM orders WHERE id = ?");
            $stmt->execute([$this->resourceId]);

            $this->sendResponse(200, ['message' => 'Order deleted successfully']);
        } catch (PDOException $e) {
            $this->sendResponse(500, ['error' => 'Failed to delete order']);
        }
    }

    private function getInputData() {
        $input = file_get_contents('php://input');
        $data = json_decode($input, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->sendResponse(400, ['error' => 'Invalid JSON data']);
        }

        return $data;
    }

    private function validateOrderData($data, $isCreate = true) {
        $errors = [];

        if ($isCreate) {
            $requiredFields = ['user_id', 'total_amount'];
            foreach ($requiredFields as $field) {
                if (!isset($data[$field])) {
                    $errors[] = "Field '$field' is required";
                }
            }
        }

        // Валидация user_id
        if (isset($data['user_id']) && (!is_numeric($data['user_id']) || $data['user_id'] <= 0)) {
            $errors[] = 'User ID must be a positive integer';
        }

        // Валидация total_amount
        if (isset($data['total_amount'])) {
            if (!is_numeric($data['total_amount']) || $data['total_amount'] < 0) {
                $errors[] = 'Total amount must be a non-negative number';
            }

            // Проверка формата decimal (10,2)
            if ($data['total_amount'] > 99999999.99) {
                $errors[] = 'Total amount is too large';
            }
        }

        // Валидация status
        $allowedStatuses = ['new', 'processing', 'shipped', 'delivered'];
        if (isset($data['status']) && !in_array($data['status'], $allowedStatuses)) {
            $errors[] = 'Status must be one of: ' . implode(', ', $allowedStatuses);
        }

        return $errors;
    }

    private function sendResponse($statusCode, $data) {
        http_response_code($statusCode);
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// Запуск API
try {
    $api = new OrderAPI();
    $api->handleRequest();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
?>