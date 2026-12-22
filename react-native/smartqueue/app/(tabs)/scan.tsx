import {
  View,
  Text,
  StyleSheet,
  TouchableOpacity,
  Linking,
  Platform,
  Modal,
} from "react-native";
import { Ionicons } from "@expo/vector-icons";
import { router } from "expo-router";
import { useState, useEffect, useCallback } from "react";
import {
  CameraView,
  useCameraPermissions,
  BarcodeScanningResult,
} from "expo-camera";
import { useSafeAreaInsets } from "react-native-safe-area-context";
import { useTicket } from "../../src/store/ticketStore";
import { useCustomAlert } from "../../src/hooks/useCustomAlert";
import axiosClient from "../../src/api/axiosClient";
import { savePendingScan } from "../../src/utils/pendingScan";

export default function ScanScreen() {
  const insets = useSafeAreaInsets();
  const [permission, requestPermission] = useCameraPermissions();
  const [scanned, setScanned] = useState(false);
  const [flashEnabled, setFlashEnabled] = useState(false);
  const [isProcessing, setIsProcessing] = useState(false);
  const [showSuccessModal, setShowSuccessModal] = useState(false);
  const [showExistingModal, setShowExistingModal] = useState(false);
  const [ticketInfo, setTicketInfo] = useState<any>(null);
  const { fetchActiveTicket } = useTicket();
  const { AlertComponent, showError, showWarning } = useCustomAlert();

  // Handle QR code scan result
  const handleBarCodeScanned = useCallback(
    async (result: BarcodeScanningResult) => {
      if (scanned || isProcessing) return;

      setScanned(true);
      setIsProcessing(true);

      try {
        const { data } = result;

        // Formats lus :
        // 1. smartq://service/{uuid} - QR code de service (vqs:// : codes imprimés
        //    avant le renommage, même token)
        // 2. smartqueue://establishment/{id} - ancien QR d'établissement
        // 3. Un nombre seul - ancien identifiant d'établissement

        let serviceToken: string | null = null;
        let establishmentId: string | null = null;

        const serviceMatch = /^(?:smartq|vqs):\/\/service\/([0-9a-f-]{36})$/i.exec(data.trim());
        if (serviceMatch) {
          serviceToken = serviceMatch[1];
        } else if (data.startsWith("https://") && data.includes("/s/")) {
          // Web URL format: https://app.vqs.com/s/{uuid}
          const parts = data.split("/s/");
          if (parts.length > 1) {
            serviceToken = parts[1];
          }
        } else if (data.startsWith("smartqueue://establishment/")) {
          // Legacy format
          establishmentId = data.replace("smartqueue://establishment/", "");
        } else if (data.startsWith("http")) {
          // Handle web URLs - extract ID from URL
          const urlParts = data.split("/");
          establishmentId = urlParts[urlParts.length - 1];
        } else if (/^\d+$/.test(data)) {
          // Just a number
          establishmentId = data;
        }

        // Handle VQS service QR code - direct ticket creation
        if (serviceToken) {
          try {
            const response = await axiosClient.post("/qr-scan", {
              qr_content: data,
            });

            const resultData = response.data;

            if (resultData.action === "show_existing") {
              // User already has a ticket for this service today
              setTicketInfo(resultData.ticket);
              setShowExistingModal(true);
            } else if (resultData.action === "created") {
              // New ticket created
              setTicketInfo(resultData.ticket);
              setShowSuccessModal(true);
            }
          } catch (error: any) {
            const errorMsg =
              error?.response?.data?.message ||
              "Erreur lors de la création du ticket";
            const serviceStatus = error?.response?.data?.service_status;

            if (error?.response?.status === 401) {
              showWarning(
                "Connexion requise",
                "Vous devez être connecté pour créer un ticket.",
                "Se connecter",
                // Le ticket sera pris juste après la connexion
                () => {
                  savePendingScan(data).finally(() => router.push("/login"));
                },
                "Annuler",
              );
              setScanned(false);
              setIsProcessing(false);
            } else if (serviceStatus === "closed") {
              showError("File fermée", errorMsg);
              setScanned(false);
              setIsProcessing(false);
            } else {
              showError("Erreur", errorMsg);
              setScanned(false);
              setIsProcessing(false);
            }
          }
          return;
        }

        // Legacy establishment QR code handling
        if (!establishmentId) {
          showError("QR Code invalide", "Ce QR code n'est pas un code SmartQ valide.");
          setScanned(false);
          setIsProcessing(false);
          return;
        }

        // Navigate to service selection — per-service duplicate check happens in ServiceDetailsScreen
        router.push({
          pathname: "/service-details",
          params: { establishmentId, fromQr: "true" },
        });
        setIsProcessing(false);
      } catch (error) {
        console.error("Error processing QR code:", error);
        showError("Erreur", "Impossible de traiter le QR code. Veuillez réessayer.");
        setScanned(false);
        setIsProcessing(false);
      }
    },
    [scanned, isProcessing, showError],
  );

  // Request permission if not granted
  useEffect(() => {
    if (permission && !permission.granted && permission.canAskAgain) {
      requestPermission();
    }
  }, [permission, requestPermission]);

  // Permission not granted
  if (!permission) {
    return (
      <View style={styles.container}>
        <View style={styles.centerContent}>
          <Ionicons name="camera-outline" size={64} color="#8E8E93" />
          <Text style={styles.permissionTitle}>Chargement...</Text>
        </View>
      </View>
    );
  }

  if (!permission.granted) {
    return (
      <View style={styles.container}>
        <View style={styles.centerContent}>
          <View style={styles.permissionIconContainer}>
            <Ionicons name="camera-outline" size={64} color="#FF3B30" />
          </View>
          <Text style={styles.permissionTitle}>Accès à la caméra requis</Text>
          <Text style={styles.permissionText}>
            Pour scanner des QR codes, SmartQ a besoin d&apos;accéder à
            votre caméra.
          </Text>
          <TouchableOpacity
            style={styles.permissionButton}
            onPress={requestPermission}
          >
            <Text style={styles.permissionButtonText}>Autoriser la caméra</Text>
          </TouchableOpacity>
          <TouchableOpacity
            style={styles.settingsButton}
            onPress={() => {
              if (Platform.OS === "ios") {
                Linking.openURL("app-settings:");
              } else {
                Linking.openSettings();
              }
            }}
          >
            <Text style={styles.settingsButtonText}>Ouvrir les paramètres</Text>
          </TouchableOpacity>
        </View>
      </View>
    );
  }

  return (
    <View style={styles.container}>
      {/* Camera View */}
      <CameraView
        style={styles.camera}
        facing="back"
        enableTorch={flashEnabled}
        onBarcodeScanned={scanned ? undefined : handleBarCodeScanned}
        barcodeScannerSettings={{
          barcodeTypes: ["qr"],
        }}
      />

      {/* Overlay */}
      <View style={[styles.overlay, { paddingTop: insets.top + 20 }]}>
        {/* Header */}
        <View style={styles.header}>
          <TouchableOpacity
            style={styles.closeButton}
            onPress={() => router.back()}
          >
            <Ionicons name="close" size={24} color="white" />
          </TouchableOpacity>
          <Text style={styles.headerTitle}>Scanner QR Code</Text>
          <TouchableOpacity
            style={styles.flashButton}
            onPress={() => setFlashEnabled(!flashEnabled)}
          >
            <Ionicons
              name={flashEnabled ? "flash" : "flash-off"}
              size={24}
              color={flashEnabled ? "#FFD60A" : "white"}
            />
          </TouchableOpacity>
        </View>

        {/* Scanner Frame */}
        <View style={styles.scannerContainer}>
          <View style={styles.scannerFrame}>
            {/* Corner decorations */}
            <View style={[styles.corner, styles.topLeft]} />
            <View style={[styles.corner, styles.topRight]} />
            <View style={[styles.corner, styles.bottomLeft]} />
            <View style={[styles.corner, styles.bottomRight]} />

            {/* Scanning line animation */}
            {isProcessing && <View style={styles.scanningLine} />}
          </View>
          <Text style={styles.scannerHint}>
            {isProcessing
              ? "Traitement en cours..."
              : "Positionnez le QR code dans le cadre"}
          </Text>
        </View>

        {/* Instructions */}
        <View style={styles.instructions}>
          <View style={styles.instructionItem}>
            <View style={styles.instructionIcon}>
              <Ionicons name="sunny-outline" size={20} color="#007AFF" />
            </View>
            <Text style={styles.instructionText}>
              Assurez-vous d&apos;avoir suffisamment de lumière
            </Text>
          </View>
          <View style={styles.instructionItem}>
            <View style={styles.instructionIcon}>
              <Ionicons
                name="phone-portrait-outline"
                size={20}
                color="#007AFF"
              />
            </View>
            <Text style={styles.instructionText}>
              Tenez votre téléphone à environ 20cm du QR code
            </Text>
          </View>
          <View style={styles.instructionItem}>
            <View style={styles.instructionIcon}>
              <Ionicons name="scan-outline" size={20} color="#007AFF" />
            </View>
            <Text style={styles.instructionText}>
              Le scan se fait automatiquement
            </Text>
          </View>
        </View>

        {/* Rescan button */}
        {scanned && !isProcessing && (
          <TouchableOpacity
            style={styles.rescanButton}
            onPress={() => setScanned(false)}
          >
            <Ionicons name="refresh" size={20} color="white" />
            <Text style={styles.rescanButtonText}>Scanner à nouveau</Text>
          </TouchableOpacity>
        )}
      </View>

      {/* Success Modal */}
      <Modal
        animationType="slide"
        transparent={true}
        visible={showSuccessModal}
        onRequestClose={() => setShowSuccessModal(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={styles.modalContent}>
            <View style={styles.modalIconContainer}>
              <Ionicons name="checkmark-circle" size={60} color="#4CAF50" />
            </View>
            <Text style={styles.modalTitle}>Ticket créé !</Text>
            <Text style={styles.modalSubtitle}>{ticketInfo?.service_name}</Text>

            <View style={styles.ticketInfoBox}>
              <View style={styles.ticketRow}>
                <Text style={styles.ticketLabel}>Numéro:</Text>
                <Text style={styles.ticketValue}>{ticketInfo?.number}</Text>
              </View>
              <View style={styles.ticketRow}>
                <Text style={styles.ticketLabel}>Position:</Text>
                <Text style={styles.ticketValue}>{ticketInfo?.position}</Text>
              </View>
              <View style={styles.ticketRow}>
                <Text style={styles.ticketLabel}>Attente estimée:</Text>
                <Text style={styles.ticketValue}>
                  {ticketInfo?.estimated_wait_minutes} min
                </Text>
              </View>
            </View>

            <TouchableOpacity
              style={styles.modalButton}
              onPress={async () => {
                setShowSuccessModal(false);
                setScanned(false);
                setIsProcessing(false);
                await fetchActiveTicket().catch(() => undefined);
                router.push(`/live-ticket?ticketId=${ticketInfo?.id}`);
              }}
            >
              <Text style={styles.modalButtonText}>Voir mon ticket</Text>
            </TouchableOpacity>
          </View>
        </View>
      </Modal>

      {/* Existing Ticket Modal */}
      <Modal
        animationType="slide"
        transparent={true}
        visible={showExistingModal}
        onRequestClose={() => setShowExistingModal(false)}
      >
        <View style={styles.modalOverlay}>
          <View style={styles.modalContent}>
            <View style={styles.modalIconContainer}>
              <Ionicons name="ticket-outline" size={60} color="#FF9500" />
            </View>
            <Text style={styles.modalTitle}>Ticket existant</Text>
            <Text style={styles.modalSubtitle}>{ticketInfo?.service_name}</Text>

            <View style={styles.ticketInfoBox}>
              <View style={styles.ticketRow}>
                <Text style={styles.ticketLabel}>Numéro:</Text>
                <Text style={styles.ticketValue}>{ticketInfo?.number}</Text>
              </View>
              <View style={styles.ticketRow}>
                <Text style={styles.ticketLabel}>Position:</Text>
                <Text style={styles.ticketValue}>{ticketInfo?.position}</Text>
              </View>
              <View style={styles.ticketRow}>
                <Text style={styles.ticketLabel}>Statut:</Text>
                <Text style={styles.ticketValue}>{ticketInfo?.status}</Text>
              </View>
            </View>

            <TouchableOpacity
              style={styles.modalButton}
              onPress={async () => {
                setShowExistingModal(false);
                setScanned(false);
                setIsProcessing(false);
                await fetchActiveTicket().catch(() => undefined);
                router.push(`/live-ticket?ticketId=${ticketInfo?.id}`);
              }}
            >
              <Text style={styles.modalButtonText}>Voir mon ticket</Text>
            </TouchableOpacity>
          </View>
        </View>
      </Modal>

      {AlertComponent}
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: "black",
  },
  camera: {
    flex: 1,
  },
  overlay: {
    position: "absolute",
    top: 0,
    left: 0,
    right: 0,
    bottom: 0,
    backgroundColor: "rgba(0,0,0,0.4)",
  },
  centerContent: {
    flex: 1,
    justifyContent: "center",
    alignItems: "center",
    padding: 40,
  },
  header: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "space-between",
    paddingHorizontal: 20,
    paddingVertical: 10,
  },
  closeButton: {
    width: 44,
    height: 44,
    borderRadius: 22,
    backgroundColor: "rgba(255,255,255,0.2)",
    justifyContent: "center",
    alignItems: "center",
  },
  headerTitle: {
    fontSize: 18,
    fontWeight: "700",
    color: "white",
  },
  flashButton: {
    width: 44,
    height: 44,
    borderRadius: 22,
    backgroundColor: "rgba(255,255,255,0.2)",
    justifyContent: "center",
    alignItems: "center",
  },
  scannerContainer: {
    flex: 1,
    justifyContent: "center",
    alignItems: "center",
  },
  scannerFrame: {
    width: 280,
    height: 280,
    position: "relative",
  },
  corner: {
    position: "absolute",
    width: 40,
    height: 40,
    borderColor: "#007AFF",
  },
  topLeft: {
    top: 0,
    left: 0,
    borderTopWidth: 4,
    borderLeftWidth: 4,
    borderTopLeftRadius: 12,
  },
  topRight: {
    top: 0,
    right: 0,
    borderTopWidth: 4,
    borderRightWidth: 4,
    borderTopRightRadius: 12,
  },
  bottomLeft: {
    bottom: 0,
    left: 0,
    borderBottomWidth: 4,
    borderLeftWidth: 4,
    borderBottomLeftRadius: 12,
  },
  bottomRight: {
    bottom: 0,
    right: 0,
    borderBottomWidth: 4,
    borderRightWidth: 4,
    borderBottomRightRadius: 12,
  },
  scanningLine: {
    position: "absolute",
    top: "50%",
    left: 10,
    right: 10,
    height: 2,
    backgroundColor: "#007AFF",
    shadowColor: "#007AFF",
    shadowOffset: { width: 0, height: 0 },
    shadowOpacity: 1,
    shadowRadius: 10,
  },
  scannerHint: {
    marginTop: 24,
    fontSize: 16,
    color: "white",
    textAlign: "center",
    fontWeight: "500",
  },
  instructions: {
    backgroundColor: "rgba(0,0,0,0.7)",
    marginHorizontal: 20,
    marginBottom: 60,
    borderRadius: 16,
    padding: 20,
  },
  instructionItem: {
    flexDirection: "row",
    alignItems: "center",
    marginBottom: 12,
  },
  instructionIcon: {
    width: 36,
    height: 36,
    borderRadius: 18,
    backgroundColor: "rgba(0,122,255,0.2)",
    justifyContent: "center",
    alignItems: "center",
    marginRight: 12,
  },
  instructionText: {
    flex: 1,
    fontSize: 14,
    color: "white",
    lineHeight: 20,
  },
  rescanButton: {
    position: "absolute",
    bottom: 40,
    alignSelf: "center",
    backgroundColor: "#007AFF",
    flexDirection: "row",
    alignItems: "center",
    paddingHorizontal: 24,
    paddingVertical: 14,
    borderRadius: 25,
    gap: 8,
  },
  rescanButtonText: {
    color: "white",
    fontSize: 16,
    fontWeight: "600",
  },
  permissionIconContainer: {
    width: 100,
    height: 100,
    borderRadius: 50,
    backgroundColor: "rgba(255,59,48,0.1)",
    justifyContent: "center",
    alignItems: "center",
    marginBottom: 24,
  },
  permissionTitle: {
    fontSize: 22,
    fontWeight: "700",
    color: "#1D1D1F",
    textAlign: "center",
    marginBottom: 12,
  },
  permissionText: {
    fontSize: 16,
    color: "#8E8E93",
    textAlign: "center",
    lineHeight: 24,
    marginBottom: 32,
  },
  permissionButton: {
    backgroundColor: "#007AFF",
    paddingHorizontal: 32,
    paddingVertical: 14,
    borderRadius: 12,
    marginBottom: 12,
  },
  permissionButtonText: {
    color: "white",
    fontSize: 16,
    fontWeight: "600",
  },
  settingsButton: {
    paddingHorizontal: 32,
    paddingVertical: 14,
  },
  settingsButtonText: {
    color: "#007AFF",
    fontSize: 16,
    fontWeight: "600",
  },
  modalOverlay: {
    flex: 1,
    backgroundColor: "rgba(0,0,0,0.5)",
    justifyContent: "center",
    alignItems: "center",
  },
  modalContent: {
    backgroundColor: "white",
    borderRadius: 24,
    padding: 32,
    width: "85%",
    maxWidth: 340,
    alignItems: "center",
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 20 },
    shadowOpacity: 0.25,
    shadowRadius: 40,
    elevation: 10,
  },
  modalIconContainer: {
    marginBottom: 16,
  },
  modalTitle: {
    fontSize: 24,
    fontWeight: "700",
    color: "#1D1D1F",
    marginBottom: 4,
    textAlign: "center",
  },
  modalSubtitle: {
    fontSize: 16,
    color: "#8E8E93",
    marginBottom: 24,
    textAlign: "center",
  },
  ticketInfoBox: {
    backgroundColor: "#F5F5F7",
    borderRadius: 16,
    padding: 20,
    width: "100%",
    marginBottom: 24,
  },
  ticketRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    paddingVertical: 8,
  },
  ticketLabel: {
    fontSize: 14,
    color: "#8E8E93",
  },
  ticketValue: {
    fontSize: 16,
    fontWeight: "600",
    color: "#1D1D1F",
  },
  modalButton: {
    backgroundColor: "#007AFF",
    paddingVertical: 16,
    paddingHorizontal: 32,
    borderRadius: 14,
    width: "100%",
    alignItems: "center",
  },
  modalButtonText: {
    color: "white",
    fontSize: 17,
    fontWeight: "600",
  },
});