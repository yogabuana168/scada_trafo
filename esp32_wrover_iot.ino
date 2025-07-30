#include <TinyGPS++.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <HardwareSerial.h>

const char* ssid = "HOKIku";
const char* password = "Banjarmasin89";

#define GPS_RX_PIN 13
#define GPS_TX_PIN 12
#define SCT013_R_PIN 36
#define SCT013_S_PIN 39
#define SCT013_T_PIN 34
#define SW520_PIN    14

HardwareSerial GPSSerial(2); // UART2
TinyGPSPlus gps;

String id = "1";
String lastDataString = "";
bool wifiReady = false;

void setup() {
  Serial.begin(115200);
  GPSSerial.begin(9600, SERIAL_8N1, GPS_RX_PIN, GPS_TX_PIN);
  analogReadResolution(12);
  pinMode(SW520_PIN, INPUT);

  Serial.print("Menghubungkan WiFi ke "); Serial.println(ssid);
  WiFi.mode(WIFI_STA);
  WiFi.begin(ssid, password);
  int cnt = 0;
  while (WiFi.status() != WL_CONNECTED && cnt++ < 30) {
    Serial.print(".");
    delay(400);
  }
  if (WiFi.status() == WL_CONNECTED) {
    Serial.print("\nWiFi Terkoneksi! IP: ");
    Serial.println(WiFi.localIP());
    wifiReady = true;
  } else {
    Serial.println("\n[ERROR] WiFi gagal terkoneksi!");
    wifiReady = false;
  }
  Serial.println("Ketik 'data' untuk cek data terakhir, 'kirim' untuk kirim ke server.");
}

void loop() {
  // Update GPS data
  while (GPSSerial.available()) gps.encode(GPSSerial.read());

  // Baca sensor
  int rawR = analogRead(SCT013_R_PIN);
  int rawS = analogRead(SCT013_S_PIN);
  int rawT = analogRead(SCT013_T_PIN);
  float iR = ((rawR / 4095.0) * 3.3 - 1.65) / 0.066;
  float iS = ((rawS / 4095.0) * 3.3 - 1.65) / 0.066;
  float iT = ((rawT / 4095.0) * 3.3 - 1.65) / 0.066;
  int sw520State = digitalRead(SW520_PIN);
  int utcHour = gps.time.hour();
  int witaHour = (utcHour + 8) % 24;

  char buf[256];
  snprintf(buf, sizeof(buf),
    "ID: %s | Lat: %.6f | Lon: %.6f | Sat: %d | R: %.3fA | S: %.3fA | T: %.3fA | SW520: %s | UTC: %02d:%02d:%02d | WITA: %02d:%02d:%02d",
    id.c_str(),
    gps.location.isValid() ? gps.location.lat() : 0.0,
    gps.location.isValid() ? gps.location.lng() : 0.0,
    gps.satellites.value(),
    iR, iS, iT,
    sw520State == HIGH ? "ON" : "OFF",
    gps.time.hour(), gps.time.minute(), gps.time.second(),
    witaHour, gps.time.minute(), gps.time.second()
  );
  lastDataString = String(buf);

  // Cek perintah Serial
  if (Serial.available()) {
    String cmd = Serial.readStringUntil('\n');
    cmd.trim();
    if (cmd.equalsIgnoreCase("data")) {
      Serial.println("==================================");
      Serial.print("[INFO] Status WiFi: ");
      Serial.println((WiFi.status() == WL_CONNECTED) ? "SIAP" : "TIDAK TERKONEKSI");
      Serial.println("[DATA TERAKHIR YANG SIAP DIKIRIM]");
      Serial.println(lastDataString);
      Serial.println("==================================");
    } else if (cmd.equalsIgnoreCase("kirim")) {
      kirimKeEndpoint();
    } else if (cmd.startsWith("setid=")) {
      id = cmd.substring(6);
      Serial.print("[INFO] ID diganti menjadi: "); Serial.println(id);
    }
  }
}

void kirimKeEndpoint() {
  // --- Parse data string ke JSON object ---
  String json = "{";
  json += "\"ID\":\"" + id + "\"";

  float lat = ambilFloat(lastDataString, "Lat: ", " | Lon");
  float lon = ambilFloat(lastDataString, "Lon: ", " | Sat");
  int sat = ambilInt(lastDataString, "Sat: ", " | R");
  float r = ambilFloat(lastDataString, "R: ", "A | S");
  float s = ambilFloat(lastDataString, "S: ", "A | T");
  float t = ambilFloat(lastDataString, "T: ", "A | SW520");
  String sw520 = ambilString(lastDataString, "SW520: ", " | UTC");
  String utc = ambilString(lastDataString, "UTC: ", " | WITA");
  String wita = ambilString(lastDataString, "WITA: ", "");

  json += ",\"Lat\":" + String(lat, 6);
  json += ",\"Lon\":" + String(lon, 6);
  json += ",\"Sat\":" + String(sat);
  json += ",\"R\":" + String(r, 3);
  json += ",\"S\":" + String(s, 3);
  json += ",\"T\":" + String(t, 3);
  json += ",\"SW520\":\"" + sw520 + "\"";
  json += ",\"UTC\":\"" + utc + "\"";
  json += ",\"WITA\":\"" + wita + "\"";
  json += "}";

  // --- Kirim ke endpoint ---
  if (WiFi.status() == WL_CONNECTED) {
    HTTPClient http;
    http.begin("http://scada.168fix.com/endpoint/iot_receive.php?token=12345678");
    http.addHeader("Content-Type", "application/json");
    int httpResponseCode = http.POST(json);

    Serial.print("RESPON SERVER (");
    Serial.print(httpResponseCode);
    Serial.println("):");
    String resp = http.getString();
    Serial.println(resp);

    if (httpResponseCode == 200 && resp.indexOf("ok") >= 0) {
      Serial.println("*** [SUKSES] Data terkirim ke server! ***");
    } else {
      Serial.println("*** [GAGAL] Data TIDAK terkirim dengan baik. ***");
    }
    http.end();
  } else {
    Serial.println("WiFi tidak terkoneksi!");
  }
}

// Fungsi parsing string (aman untuk float, int, dan string)
float ambilFloat(String src, String key, String endKey) {
  int idx = src.indexOf(key);
  if (idx < 0) return 0;
  idx += key.length();
  int endIdx = (endKey == "") ? src.length() : src.indexOf(endKey, idx);
  return src.substring(idx, endIdx).toFloat();
}
int ambilInt(String src, String key, String endKey) {
  return (int)ambilFloat(src, key, endKey);
}
String ambilString(String src, String key, String endKey) {
  int idx = src.indexOf(key);
  if (idx < 0) return "";
  idx += key.length();
  int endIdx = (endKey == "") ? src.length() : src.indexOf(endKey, idx);
  String out = src.substring(idx, endIdx);
  out.trim();
  return out;
}
