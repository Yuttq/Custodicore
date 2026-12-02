import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect } from '@react-navigation/native';
import React, { useCallback, useEffect, useState } from 'react';
import { Linking, Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { EmptyState, LoadingSpinner } from '../components';
import {
  Button,
  Card,
  StackScreenHeader,
  colors,
  commonStyles,
  layout,
  spacing,
  typography,
} from '../designSystem';
import { getComplianceRecords, getFacilityContact } from '../services/api';
import { normalizeComplianceRecords, recordPresentation, statusSummary } from '../utils/complianceRecord';
import { normalizeFacilityContact, telLink } from '../utils/facilityContact';

const TONES = {
  success: { fg: colors.successText, bg: 'rgba(22, 163, 74, 0.08)', border: 'rgba(22, 163, 74, 0.25)' },
  warning: { fg: colors.warningText, bg: 'rgba(245, 158, 11, 0.10)', border: 'rgba(245, 158, 11, 0.30)' },
  danger: { fg: colors.dangerStrong, bg: 'rgba(239, 68, 68, 0.07)', border: 'rgba(239, 68, 68, 0.25)' },
  neutral: { fg: colors.textSecondary, bg: 'rgba(107, 114, 128, 0.12)', border: colors.border },
};

/** The one status card (also says "No violations on record" when clear). */
function StatusCard({ status, recordCount }) {
  const s = statusSummary(status, recordCount);
  const tone = TONES[s.tone];

  return (
    <View
      style={[styles.statusCard, { backgroundColor: tone.bg, borderColor: tone.border }]}
      accessible
      accessibilityLabel={`${s.title}. ${s.lines.join(' ')}`}
    >
      <Ionicons name={s.icon} size={22} color={tone.fg} />
      <View style={styles.flex}>
        <Text style={[styles.statusTitle, { color: tone.fg }]}>{s.title}</Text>
        {s.lines.map((line) => (
          <Text key={line} style={styles.statusLine}>
            {line}
          </Text>
        ))}
      </View>
    </View>
  );
}

/** One confirmed violation: type + chip, one date line, the visitor summary. */
function RecordRow({ record, last }) {
  const p = recordPresentation(record);
  const tone = TONES[p.tone];

  return (
    <View style={[styles.recordRow, !last && styles.divider]}>
      <View style={styles.recordHeader}>
        <Text style={styles.recordTitle}>{record.typeLabel}</Text>
        <View style={[styles.chip, { backgroundColor: tone.bg }]}>
          <Text style={[styles.chipText, { color: tone.fg }]}>{p.chip}</Text>
        </View>
      </View>
      <Text style={styles.meta}>{p.meta}</Text>
      {record.summary ? <Text style={styles.summary}>{record.summary}</Text> : null}
    </View>
  );
}

/**
 * Profile › Compliance Record: the account's status and its confirmed
 * violations (GET /api/me/compliance-records). Read-only — questions go to
 * the facility (phone from GET /api/facility-contact).
 */
export default function ComplianceRecordScreen({ navigation }) {
  const [data, setData] = useState(/** @type {ReturnType<typeof normalizeComplianceRecords> | null} */ (null));
  const [error, setError] = useState(/** @type {string | null} */ (null));
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [callHref, setCallHref] = useState(/** @type {string | null} */ (null));

  const load = useCallback(async (pull = false) => {
    if (pull) setRefreshing(true);
    else setLoading(true);
    try {
      setData(normalizeComplianceRecords(await getComplianceRecords()));
      setError(null);
    } catch (e) {
      setError(e?.message || 'Could not load your compliance record.');
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  // Reload on focus: a notification may have just changed the status.
  useFocusEffect(
    useCallback(() => {
      load(false);
    }, [load]),
  );

  useEffect(() => {
    let active = true;
    getFacilityContact()
      .then((res) => {
        const contact = normalizeFacilityContact(res);
        if (active) setCallHref(contact ? telLink(contact.phone) : null);
      })
      .catch(() => {});
    return () => {
      active = false;
    };
  }, []);

  let body = null;
  if (loading && !data) {
    body = <LoadingSpinner message="Loading your compliance record…" compact />;
  } else if (error && !data) {
    body = (
      <EmptyState
        title="Couldn't load your record"
        message={error}
        emphasis="error"
        iconName="cloud-offline-outline"
        iconColor={colors.danger}
        accessibilityRole="alert"
      >
        <Button title="Retry" onPress={() => load(false)} accessibilityLabel="Retry loading your compliance record" />
      </EmptyState>
    );
  } else if (data) {
    body = (
      <>
        <StatusCard status={data.status} recordCount={data.records.length} />
        {data.records.length > 0 ? (
          <>
            <Text style={styles.sectionHeading} accessibilityRole="header">
              HISTORY
            </Text>
            <Card style={styles.card}>
              {data.records.map((record, i) => (
                <RecordRow key={record.id} record={record} last={i === data.records.length - 1} />
              ))}
            </Card>
          </>
        ) : null}
      </>
    );
  }

  return (
    <SafeAreaView style={commonStyles.safeScreen} edges={['top', 'left', 'right', 'bottom']}>
      <StackScreenHeader title="Compliance Record" navigation={navigation} />
      <ScrollView
        contentContainerStyle={commonStyles.scrollContent}
        showsVerticalScrollIndicator={false}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => load(true)} />}
      >
        {error && data ? <Text style={styles.inlineError}>{error}</Text> : null}
        {body}

        {data ? (
          callHref ? (
            <Pressable
              onPress={() => Linking.openURL(callHref).catch(() => {})}
              accessibilityRole="link"
              accessibilityLabel="Questions? Call the facility"
              hitSlop={8}
              style={({ pressed }) => [styles.contactLink, pressed && styles.pressed]}
            >
              <Text style={styles.contactText}>Questions? </Text>
              <Text style={[styles.contactText, styles.contactAction]}>Call the facility</Text>
              <Ionicons name="chevron-forward" size={14} color={colors.primaryTealDark} />
            </Pressable>
          ) : (
            <Text style={[styles.contactText, styles.contactLink]}>Questions? Please contact the facility.</Text>
          )
        ) : null}
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  statusCard: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: spacing.sm,
    paddingHorizontal: spacing.md,
    paddingVertical: spacing.sm + spacing.xs,
    borderRadius: layout.cardRadius,
    borderWidth: 1,
  },
  statusTitle: {
    ...typography.body,
    fontWeight: '700',
    marginBottom: 2,
  },
  statusLine: {
    ...typography.metadata,
    color: colors.textPrimary,
  },
  sectionHeading: {
    ...typography.sectionLabel,
    color: colors.textSecondary,
    marginTop: spacing.md,
    marginBottom: spacing.sm,
  },
  card: {
    borderRadius: layout.cardRadius,
    paddingHorizontal: spacing.md,
    paddingVertical: spacing.xs,
  },
  recordRow: {
    paddingVertical: spacing.sm,
    gap: 2,
  },
  divider: {
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: colors.border,
  },
  recordHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
  },
  recordTitle: {
    ...typography.body,
    fontWeight: '600',
    color: colors.textPrimary,
    flex: 1,
  },
  chip: {
    paddingHorizontal: spacing.sm,
    paddingVertical: 2,
    borderRadius: layout.chipRadius,
  },
  chipText: {
    ...typography.statusLabel,
    fontWeight: '600',
  },
  meta: {
    ...typography.metadata,
    color: colors.textSecondary,
  },
  summary: {
    ...typography.metadata,
    color: colors.textPrimary,
  },
  inlineError: {
    ...typography.metadata,
    color: colors.danger,
    marginBottom: spacing.sm,
  },
  contactLink: {
    flexDirection: 'row',
    alignItems: 'center',
    marginTop: spacing.md,
    paddingVertical: spacing.xs,
  },
  contactText: {
    ...typography.metadata,
    color: colors.textSecondary,
  },
  contactAction: {
    color: colors.primaryTealDark,
    fontWeight: '600',
  },
  pressed: { opacity: 0.7 },
});
