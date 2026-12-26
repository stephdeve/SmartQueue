/**
 * Carte de l'app : MapLibre avec les tuiles gratuites d'OpenFreeMap (données
 * OpenStreetMap), sans clé ni compte de facturation, sur Android comme sur iOS.
 *
 * Remplace react-native-maps : sur Android, celui-ci passe par Google Maps, qui
 * exige une clé liée à un compte de facturation Google Cloud et fait planter
 * l'écran sans elle.
 *
 * Reprend le sous-ensemble de l'API de react-native-maps utilisé par l'app
 * (MapView, Marker, Polyline, animateToRegion, fitToCoordinates) pour garder les
 * écrans tels quels. Coordonnées en { latitude, longitude } comme avant ; MapLibre
 * les veut en [longitude, latitude].
 */
import React, { useId, useMemo } from "react";
import { Dimensions, StyleProp, View, ViewStyle } from "react-native";
import {
  Camera,
  type CameraRef,
  GeoJSONSource,
  Layer,
  Map,
  Marker as MapLibreMarker,
  NativeUserLocation,
} from "@maplibre/maplibre-react-native";

/** Style OpenFreeMap « Liberty » : public, sans clé, attribution OpenStreetMap incluse. */
export const MAP_STYLE_URL = "https://tiles.openfreemap.org/styles/liberty";

export interface LatLng {
  latitude: number;
  longitude: number;
}

export interface Region extends LatLng {
  latitudeDelta: number;
  longitudeDelta: number;
}

export interface EdgePadding {
  top: number;
  right: number;
  bottom: number;
  left: number;
}

type LngLat = [longitude: number, latitude: number];

const toLngLat = (c: LatLng): LngLat => [c.longitude, c.latitude];

/**
 * Zoom MapLibre (tuiles de 512 px) qui montre l'écart de longitude de la région
 * sur la largeur de l'écran, comme latitudeDelta/longitudeDelta dans react-native-maps.
 */
function zoomForRegion(region: Region): number {
  const width = Dimensions.get("window").width;
  const delta = Math.max(region.longitudeDelta, 1e-6);
  return Math.min(20, Math.max(1, Math.log2((360 * width) / (512 * delta))));
}

function sameRegion(a?: Region | null, b?: Region | null): boolean {
  return (
    !!a &&
    !!b &&
    a.latitude === b.latitude &&
    a.longitude === b.longitude &&
    a.latitudeDelta === b.latitudeDelta &&
    a.longitudeDelta === b.longitudeDelta
  );
}

export interface MapViewProps {
  style?: StyleProp<ViewStyle>;
  /** Région affichée ; la carte s'y déplace quand elle change. */
  region?: Region | null;
  /** Région du premier affichage seulement. */
  initialRegion?: Region;
  /** Point bleu de la position de l'usager (permission de localisation requise). */
  showsUserLocation?: boolean;
  /** Suit la position de l'usager, si aucune `region` n'est imposée. */
  followsUserLocation?: boolean;
  /** L'usager déplace la carte du doigt. */
  onPanDrag?: () => void;
  children?: React.ReactNode;
}

/**
 * Composant de classe, comme dans react-native-maps : les écrans gardent
 * `useRef<MapView>` et appellent animateToRegion / fitToCoordinates.
 */
export default class MapView extends React.Component<MapViewProps> {
  private camera = React.createRef<CameraRef>();

  componentDidUpdate(previous: MapViewProps) {
    const { region } = this.props;
    if (region && !sameRegion(region, previous.region)) {
      this.camera.current?.easeTo({ center: toLngLat(region), zoom: zoomForRegion(region), duration: 300 });
    }
  }

  animateToRegion(region: Region, duration = 500) {
    this.camera.current?.easeTo({ center: toLngLat(region), zoom: zoomForRegion(region), duration });
  }

  fitToCoordinates(coordinates: LatLng[], options?: { edgePadding?: EdgePadding; animated?: boolean }) {
    if (coordinates.length === 0) return;
    const lngs = coordinates.map((c) => c.longitude);
    const lats = coordinates.map((c) => c.latitude);
    // Points confondus : un cadre minimal, sinon le zoom part au maximum
    const margin = 0.001;
    this.camera.current?.fitBounds(
      [Math.min(...lngs) - margin, Math.min(...lats) - margin, Math.max(...lngs) + margin, Math.max(...lats) + margin],
      { padding: options?.edgePadding, duration: options?.animated === false ? 0 : 500 },
    );
  }

  private handleRegionWillChange = (event: { nativeEvent: { userInteraction: boolean } }) => {
    if (event.nativeEvent.userInteraction) this.props.onPanDrag?.();
  };

  render() {
    const { style, region, initialRegion, showsUserLocation, followsUserLocation, children } = this.props;
    const start = region ?? initialRegion;

    // androidView="texture" : par défaut, Android dessine la carte dans une
    // SurfaceView qui perce un trou dans la fenêtre de l'app ; ce trou peut
    // dépasser la carte et laisser en noir l'en-tête et le bas de l'écran
    // (constaté sur Explorer une fois les marqueurs posés). Une TextureView
    // reste dans l'arbre des vues normal et n'a pas ce défaut.
    return (
      <Map
        style={style}
        mapStyle={MAP_STYLE_URL}
        logo={false}
        androidView="texture"
        onRegionWillChange={this.handleRegionWillChange}
      >
        <Camera
          ref={this.camera}
          initialViewState={start ? { center: toLngLat(start), zoom: zoomForRegion(start) } : undefined}
          trackUserLocation={followsUserLocation && !region ? "default" : undefined}
        />
        {showsUserLocation ? <NativeUserLocation /> : null}
        {children}
      </Map>
    );
  }
}

export interface MarkerProps {
  coordinate: LatLng;
  onPress?: () => void;
  /** Nom lu par le lecteur d'écran (pas de bulle d'info au toucher). */
  title?: string;
  description?: string;
  /** Point du dessin posé sur la coordonnée (centre par défaut : marqueurs ronds). */
  anchor?: "center" | "bottom";
  children?: React.ReactElement;
}

/**
 * Marqueur dessiné par une vue React (pastille, icône). Marker de MapLibre garde
 * de vraies vues (mises à jour, toucher), là où ViewAnnotation les fige en image
 * sur Android.
 */
export function Marker({ coordinate, onPress, title, description, anchor = "center", children }: MarkerProps) {
  const label = [title, description].filter(Boolean).join(", ") || undefined;
  return (
    <MapLibreMarker
      lngLat={toLngLat(coordinate)}
      anchor={anchor}
      onPress={onPress ? () => onPress() : undefined}
      accessibilityLabel={label}
    >
      {children ?? <View style={{ width: 16, height: 16, borderRadius: 8, backgroundColor: "#2563EB" }} />}
    </MapLibreMarker>
  );
}

export interface PolylineProps {
  coordinates: LatLng[];
  strokeColor?: string;
  strokeWidth?: number;
}

/** Tracé (itinéraire) : une source GeoJSON et une couche de ligne. */
export function Polyline({ coordinates, strokeColor = "#2563EB", strokeWidth = 3 }: PolylineProps) {
  // Identifiants de source et de couche uniques par tracé (useId donne « :r1: »)
  const id = useId().replace(/[^a-zA-Z0-9_-]/g, "");
  const data = useMemo<GeoJSON.Feature<GeoJSON.LineString>>(
    () => ({
      type: "Feature",
      properties: {},
      geometry: { type: "LineString", coordinates: coordinates.map(toLngLat) },
    }),
    [coordinates],
  );

  if (coordinates.length < 2) return null;

  return (
    <GeoJSONSource id={`route-${id}`} data={data}>
      <Layer
        id={`route-line-${id}`}
        type="line"
        layout={{ "line-cap": "round", "line-join": "round" }}
        paint={{ "line-color": strokeColor, "line-width": strokeWidth }}
      />
    </GeoJSONSource>
  );
}
