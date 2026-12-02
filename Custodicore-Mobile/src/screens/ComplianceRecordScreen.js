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
import {
  formatRecordDate,
  normalizeComplianceRecords,
  recordPresentation,
  statusPresentation,
} from '../utils/complianceRecord';
import { normalizeFacilityContact, telLink } from '../utils/facilityContact';

const TONES = {
  success: { fg: colors.successText, bg: 'rgba(22, 163, 74, 0.10)', border: 'rgba(22, 163, 74, 0.30)' },
  warning: { fg: colors.warningText, bg: 'rgba(245, 158, 11, 0.12)', border: 'rgba(245, 158, 11, 0.35)' },
  danger: { fg: colors.dangerStrong, bg: 'rgba(239, 68, 68, 0.08)', border: 'rgba(239, 68, 68, 0.30)' },
  neutral: { fg: colors.textSecondary, bg: 'rgba(107, 114, 128, 0.12)', border: colors.border },
};

/** The current status: Clear, On Hold, Suspended (until …) or Barred. */
function StatusCard({ status }) {
  const p = statusPresentation(status.state);
  const tone = TONES[p.tone];

  return (
    <View
      style={[styles.statusCard, { backgroundColor: tone.bg, borderColor: tone.border }]}
      accessibilityRole="summary"
      accessibilityLabel={`Status: ${p.title}. ${status.message ?? ''}`}
    >
      <Ionicons name={p.icon} size={28} color={tone.fg} />
      <View style={styles.statusText}>
        <Text style={[styles.statusTitle, { color: tone.fg }]}>{p.title}</Text>
        {status.message ? <Text style={styles.statusMessage}>{status.message}</Text> : null}
      </View>
    </View>
  );
}

/** One confirmed violation. */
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
      {record.recordedOn ? (
        <Text style={styles.meta}>Recorded {formatRecordDate(record.recordedOn)}</Text>
      ) : null}
      {record.summary ? <Text style={styles.summary}>{record.summary}</Text> : null}
      <Text style={styles.meta}>{p.detail}</Text>
    </View>
  );
}

/**
 * Profile › Compliance Record: the account's status and its confirmed
 * violations (GET /api/me/compliance-records). Read-only — questions go to
 * the facility (contact from GET /api/facility-contact).
 */
export default function ComplianceRecordScreen({ navigation }) {
  const [data, setData] = useState(/** @type {ReturnType<typeof normalizeComplianceRecords> | null} */ (null));
  const [error, setError] = useState(/** @type {string | null} */ (null));
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [contact, setContact] = useState(
    /** @type {{ name: string | null; phone: string; hours: string | null } | null} */ (null),
  );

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
        if (active) setContact(normalizeFacilityContact(res));
      })
      .catch(() => {});
    return () => {
      active = false;
    };
  }, []);

  const callHref = contact ? telLink(contact.phone) : null;

  let body;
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
        <StatusCard status={data.status} />

        <Text style={styles.sectionHeading} accessibilityRole="header">
          VIOLATION HISTORY
        </Text>
        {data.records.length === 0 ? (
          <EmptyState
            iconName="shield-checkmark-outline"
            title="No violations on record"
            message="Thank you for following the facility's visiting rules."
          />
        ) : (
          <Card style={styles.card}>
            {data.records.map((record, i) => (
              <RecordRow key={record.id} record={record} last={i === data.records.length - 1} />
            ))}
          </Card>
        )}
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

        <Card style={[styles.card, styles.contactCard]}>
          <Text style={styles.contactLead}>
            Questions about your record? Please contact the facility.
          </Text>
          {contact ? (
            <View style={styles.contactRow}>
              <Ionicons name="call-outline" size={18} color={colors.primaryTealDark} />
              <View style={styles.contactText}>
                <Text style={styles.phone} selectable>
                  {contact.phone}
                </Text>
                {contact.name || contact.hours ? (
                  <Text style={styles.meta}>{[contact.name, contact.hours].filter(Boolean).join(' · ')}</Text>
                ) : null}
              </View>
              {callHref ? (
                <Pressable
                  onPress={() => Linking.openURL(callHref).catch(() => {})}
                  accessibilityRole="button"
                  accessibilityLabel={`Call ${contact.phone}`}
                  hitSlop={8}
                  style={({ pressed }) => [styles.callButton, pressed && styles.pressed]}
                >
                  <Text style={styles.callText}>Call</Text>
                </Pressable>
              ) : null}
            </View>
          ) : null}
        </Card>
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  statusCard: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: spacing.sm,
    padding: spacing.md,
    borderRadius: layout.cardRadius,
    borderWidth: 1,
    marginBottom: spacing.md,
  },
  statusText: { flex: 1 },
  statusTitle: {
    ...typography.cardTitle,
    marginBottom: spacing.xs,
  },
  statusMessage: {
    ...typography.body,
    color: colors.textPrimary,
  },
  sectionHeading: {
    ...typography.sectionLabel,
    color: colors.textSecondary,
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
  summary: {
    ...typography.body,
    color: colors.textPrimary,
  },
  meta: {
    ...typography.metadata,
    color: colors.textSecondary,
  },
  inlineError: {
    ...typography.metadata,
    color: colors.danger,
    marginBottom: spacing.sm,
  },
  contactCard: {
    marginTop: spacing.md,
    paddingVertical: spacing.sm,
  },
  contactLead: {
    ...typography.metadata,
    color: colors.textSecondary,
  },
  contactRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
    paddingTop: spacing.sm,
  },
  contactText: { flex: 1 },
  phone: {
    ...typography.body,
    fontWeight: '600',
    color: colors.textPrimary,
  },
  callButton: {
    minHeight: 36,
    paddingHorizontal: spacing.md,
    borderRadius: layout.buttonRadius,
    backgroundColor: colors.primaryTealDark,
    alignItems: 'center',
    justifyContent: 'center',
  },
  callText: {
    ...typography.metadata,
    fontWeight: '600',
    color: colors.white,
  },
  pressed: { opacity: 0.7 },
});
