import React, { useEffect, useRef, useState } from "react";
import { View, Text, TextInput, TouchableOpacity, ScrollView, Alert, ActivityIndicator, Keyboard } from "react-native";
import { StatusBar } from "expo-status-bar";
import * as ScreenOrientation from "expo-screen-orientation";
import { styles, colors } from "./styles";
import { getFactoryConfig, getPiezaCelular, resolverPiezaCelular } from "./api";
import { vistasDoorTrim } from "./factoryConfig";
import { normTipo } from "./doortrim";
import DefectoInfoModal from "./components/DefectoInfoModal";
import PantallaDoorTrim from "./PantallaDoorTrim";

// Con este nombre queda lo que resuelve, y lo que carga, este celular.
const QUIEN = "RETRABAJO DOOR";

const COLOR_ESTADO = { PENDIENTE: colors.orange, SCRAP: colors.red };
const TEXTO_ESTADO = { PENDIENTE: "RETRABAJO PENDIENTE" };

// El ornamento ya trae su nombre en el modelo; al armrest se le agrega.
const nombrePieza = (d) => `${normTipo(d?.tipo?.tipo) === "ARM_REST" ? "ARMREST " : ""}${d?.modelo || ""}`;

// Estado de la pieza entera: manda lo que falta resolver.
const estadoPieza = (defectos) =>
  ["PENDIENTE", "SCRAP"].find((e) => defectos.some((d) => d.estado === e)) || defectos[0]?.estado;

// Celular de RETRABAJO (armrest / ornamento): se escanea la pieza que cargo el otro
// celular y se define entera, RETRABAJADO o SCRAP. Eso cambia eol_defectos.estado,
// que es lo que se cuenta en el hora a hora.
// Si la pieza no tiene nada (Calidad no lo cargo o salio asi de la linea), el
// retrabajador carga el defecto aca mismo y despues la define.
export default function PantallaRetrabajoCelular({ config: configProp, onAjustes }) {
  const [config, setConfig] = useState(configProp || null);
  const [qr, setQr] = useState("");
  const [pieza, setPieza] = useState(null); // { qr, defectos }
  const [sinDefectos, setSinDefectos] = useState(null); // qr escaneado sin nada cargado
  const [cargando, setCargando] = useState(null); // qr al que se le esta marcando un defecto
  const [loading, setLoading] = useState(false);
  const [guardando, setGuardando] = useState(null);
  const [error, setError] = useState(null);
  const [exito, setExito] = useState(null);
  const [verDefecto, setVerDefecto] = useState(null);

  const qrRef = useRef(null);
  const timers = useRef({});
  // Si se escanean dos piezas seguidas, vale la respuesta de la ultima.
  const pedido = useRef(0);

  const luego = (clave, fn, ms) => {
    clearTimeout(timers.current[clave]);
    timers.current[clave] = setTimeout(fn, ms);
  };
  // El aviso se borra solo: si queda en pantalla parece del escaneo siguiente.
  const avisar = (texto) => {
    setError(texto);
    luego("aviso", () => setError(null), 4000);
  };
  // Sin foco el lector no escribe.
  const focusQr = () => luego("foco", () => qrRef.current?.focus(), 250);

  useEffect(() => {
    if (configProp) setConfig(configProp);
  }, [configProp]);

  // Vertical, salvo mientras se marca (PantallaDoorTrim la pone horizontal).
  useEffect(() => {
    if (!cargando) ScreenOrientation.lockAsync(ScreenOrientation.OrientationLock.PORTRAIT_UP).catch(() => {});
  }, [cargando]);

  useEffect(() => {
    const { LANDSCAPE } = ScreenOrientation.OrientationLock;
    if (!configProp) getFactoryConfig().then((c) => c?.data && setConfig(c.data));
    focusQr();
    return () => {
      Object.values(timers.current).forEach(clearTimeout);
      ScreenOrientation.lockAsync(LANDSCAPE).catch(() => {});
    };
  }, []);

  const buscar = async (raw) => {
    const v = String(raw || "").trim().toUpperCase();
    clearTimeout(timers.current.scan);
    setQr("");
    // El lector escribe como un teclado y Android abre el de pantalla, que tapa los
    // botones: se esconde (pierde el foco) y se devuelve el foco para el proximo.
    Keyboard.dismiss();
    focusQr();
    if (!v || guardando) return;
    const n = ++pedido.current;
    clearTimeout(timers.current.exito);
    clearTimeout(timers.current.aviso);
    setExito(null);
    setVerDefecto(null);
    setPieza(null);
    setSinDefectos(null);
    setError(null);
    setLoading(true);
    const res = await getPiezaCelular(v);
    if (n !== pedido.current) return;
    setLoading(false);
    if (res?.error || !Array.isArray(res?.data)) {
      avisar("NO SE PUDO BUSCAR LA PIEZA. ESCANEÁ DE NUEVO");
    } else if (res.data.length === 0) {
      setSinDefectos(v);
    } else {
      setPieza({ qr: v, defectos: res.data });
    }
  };

  const onScanChange = (text) => {
    setQr(text);
    if (text.trim().length >= 10) luego("scan", () => buscar(text), 350);
  };

  const salir = () => {
    pedido.current++;
    setPieza(null);
    setSinDefectos(null);
    setError(null);
    focusQr();
  };

  const guardar = async (resultado) => {
    if (guardando) return;
    setGuardando(resultado);
    const res = await resolverPiezaCelular({ qr: pieza.qr, resultado, usuario_nombre: QUIEN });
    setGuardando(null);
    if (res?.error || !res?.data) {
      Alert.alert("No se guardó", res?.message || "Reintentá.");
      return;
    }
    setExito({ resultado, nombre: nombrePieza(pieza.defectos[0]) });
    setPieza(null);
    focusQr();
    luego("exito", () => setExito(null), 2500);
  };

  // Volvio de marcar: con el defecto guardado se abre la pieza para definirla.
  const finCarga = (r) => {
    const v = cargando;
    setCargando(null);
    if (r?.guardado) return buscar(v);
    setSinDefectos(null);
    if (r?.error) avisar(r.error);
    focusQr();
  };

  const estado = pieza ? estadoPieza(pieza.defectos) : null;

  const elegir = (resultado) => {
    // SCRAP y las correcciones se confirman; el retrabajo comun va directo.
    if (resultado === "RETRABAJADO" && estado === "PENDIENTE") return guardar(resultado);
    Alert.alert(
      resultado,
      estado === "PENDIENTE" ? "¿La pieza es SCRAP?" : `La pieza está ${estado}. ¿Pasarla a ${resultado}?`,
      [
        { text: "No", style: "cancel" },
        { text: `Sí, ${resultado}`, style: resultado === "SCRAP" ? "destructive" : "default", onPress: () => guardar(resultado) },
      ]
    );
  };

  const boton = (resultado, fondo, texto) =>
    estado === resultado ? null : (
      <TouchableOpacity
        onPress={() => elegir(resultado)}
        disabled={!!guardando}
        focusable={false}
        style={[styles.bigButton, { flex: 1, paddingVertical: 24, backgroundColor: fondo, opacity: guardando ? 0.6 : 1 }]}
      >
        {guardando === resultado ? (
          <ActivityIndicator color={texto} />
        ) : (
          <Text style={[styles.bigButtonText, { color: texto, fontSize: 20 }]} numberOfLines={1} adjustsFontSizeToFit>
            {resultado}
          </Text>
        )}
      </TouchableOpacity>
    );

  if (cargando) {
    return (
      <PantallaDoorTrim user={{ id: null, name: QUIEN }} config={config} escaneo qrInicial={cargando} cargadoPor={QUIEN} onListo={finCarga} />
    );
  }

  return (
    <View style={styles.screen}>
      <StatusBar style="light" />
      {/* Mantener 3 s el titulo: servidor y uso del equipo. */}
      <TouchableOpacity activeOpacity={1} focusable={false} delayLongPress={3000} onLongPress={onAjustes} style={styles.header}>
        <Text style={styles.headerTitle}>RETRABAJO</Text>
      </TouchableOpacity>

      <View style={styles.body}>
        {pieza ? null : <Text style={styles.label}>Escaneá el ARMREST u ORNAMENTO</Text>}
        <TextInput
          ref={qrRef}
          // Con una pieza abierta se achica: deja lugar a la lista de defectos.
          style={[styles.input, pieza && { paddingVertical: 4, fontSize: 16 }]}
          value={qr}
          onChangeText={onScanChange}
          placeholder="Escaneá el QR"
          placeholderTextColor="#9ca3af"
          autoFocus
          showSoftInputOnFocus={false}
          blurOnSubmit={false}
          onSubmitEditing={(e) => buscar(e.nativeEvent.text)}
        />

        {loading ? <ActivityIndicator color={colors.green} size="large" style={{ marginTop: 40 }} /> : null}
        {error ? <Text style={styles.emptyText}>{error}</Text> : null}
        {exito ? (
          <View style={{ backgroundColor: exito.resultado === "SCRAP" ? "#b91c1c" : "#15803d", marginTop: 24, paddingVertical: 56, paddingHorizontal: 16 }}>
            <Text style={{ color: "#fff", fontSize: 34, fontWeight: "bold", textAlign: "center" }}>{exito.resultado}</Text>
            <Text style={{ color: "#fff", fontSize: 20, fontWeight: "bold", textAlign: "center", marginTop: 8 }}>{exito.nombre}</Text>
          </View>
        ) : null}
        {sinDefectos ? (
          <>
            <Text style={styles.emptyText}>ESTA PIEZA NO TIENE DEFECTOS CARGADOS</Text>
            <Text style={styles.hint}>{sinDefectos}</Text>
            <TouchableOpacity
              onPress={() => setCargando(sinDefectos)}
              focusable={false}
              style={[styles.bigButton, { backgroundColor: colors.blue, marginTop: 32, paddingVertical: 28 }]}
            >
              <Text style={[styles.bigButtonText, { color: "#fff" }]}>CARGAR DEFECTO</Text>
            </TouchableOpacity>
            <TouchableOpacity onPress={salir} focusable={false} style={{ alignSelf: "center", paddingVertical: 20, paddingHorizontal: 24 }}>
              <Text style={{ color: colors.orange, fontWeight: "bold", fontSize: 16 }}>CANCELAR</Text>
            </TouchableOpacity>
          </>
        ) : null}
        {!loading && !error && !exito && !pieza && !sinDefectos ? <Text style={styles.emptyText}>ESPERANDO ESCANEO</Text> : null}

        {pieza ? (
          <>
            <View style={{ backgroundColor: colors.yellow, padding: 10, borderRadius: 6, marginTop: 8 }}>
              <Text style={{ color: "#000", fontWeight: "bold", fontSize: 22 }}>{nombrePieza(pieza.defectos[0])}</Text>
              <Text style={{ color: "#000", fontSize: 13 }}>{pieza.qr}</Text>
            </View>
            <View style={[styles.estadoBanner, { backgroundColor: COLOR_ESTADO[estado] || colors.green, marginBottom: 10 }]}>
              <Text style={[styles.estadoText, { fontSize: 16, textAlign: "center" }]}>
                {TEXTO_ESTADO[estado] || estado} · {pieza.defectos.length} DEFECTO{pieza.defectos.length === 1 ? "" : "S"}
              </Text>
            </View>
            <ScrollView style={{ flex: 1 }}>
              {pieza.defectos.map((d) => (
                <View key={d.id} style={[styles.card, { flexDirection: "row", alignItems: "center", marginBottom: 6, paddingVertical: 6 }]}>
                  <View style={{ flex: 1 }}>
                    <Text style={[styles.cardFalla, { fontSize: 16 }]}>{[d?.falla?.codigo, String(d?.falla?.nombre || "").toUpperCase()].filter(Boolean).join(" - ")}</Text>
                    <Text style={[styles.cardMeta, { fontSize: 13, marginTop: 2 }]}>{d.created_at}</Text>
                  </View>
                  <TouchableOpacity onPress={() => setVerDefecto(d)} focusable={false} style={{ paddingHorizontal: 10, paddingVertical: 16 }}>
                    <Text style={{ color: colors.cyan, fontWeight: "bold", fontSize: 16 }}>VER FOTO</Text>
                  </TouchableOpacity>
                </View>
              ))}
            </ScrollView>
            <View style={{ flexDirection: "row", gap: 10, marginTop: 10 }}>
              {boton("RETRABAJADO", colors.green, "#000")}
              {boton("SCRAP", "#dc2626", "#fff")}
            </View>
            <TouchableOpacity onPress={salir} disabled={!!guardando} focusable={false} style={{ alignSelf: "center", paddingVertical: 12, paddingHorizontal: 24 }}>
              <Text style={{ color: colors.orange, fontWeight: "bold", fontSize: 16 }}>CANCELAR</Text>
            </TouchableOpacity>
          </>
        ) : null}
      </View>

      <DefectoInfoModal
        visible={!!verDefecto}
        defecto={verDefecto ? { ...verDefecto, imagen: null, imagen_marcada: null } : null}
        views={verDefecto ? vistasDoorTrim({ modelo: verDefecto.modelo, codigo: verDefecto.codigo, lado: verDefecto?.lado?.lado }, config) : []}
        onClose={() => {
          setVerDefecto(null);
          focusQr();
        }}
      />
    </View>
  );
}
